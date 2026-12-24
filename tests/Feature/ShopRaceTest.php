<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ShopProduct;
use App\Models\ShopReservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\ShopRaceDatabase;
use Tests\TestCase;

/** Real independent processes; never run against the salon DB. */
class ShopRaceTest extends TestCase
{
    private bool $ownsDatabase = false;

    private ?Process $worker = null;

    private ?string $marker = null;

    private ShopProduct $product;

    protected function setUp(): void
    {
        parent::setUp();
        if (! ShopRaceDatabase::isConfigured()) {
            $this->markTestSkipped('Requires a disposable MariaDB/MySQL database (BZ_SHOP_RACE_*).');
        }
        ShopRaceDatabase::connect();
        if (DB::select('show tables') !== []) {
            throw new RuntimeException('Race database must be empty; nothing was changed.');
        }
        $this->ownsDatabase = true;
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN]));
        $this->product = ShopProduct::query()->create(['title' => 'Synthetic last item', 'price_cents' => 2500, 'stock_quantity' => 1, 'is_published' => true]);
    }

    protected function tearDown(): void
    {
        $this->worker?->stop(0);
        if ($this->marker !== null && is_file($this->marker)) {
            unlink($this->marker);
        }
        if ($this->ownsDatabase) {
            DB::purge('shop_race');
            Schema::dropAllTables();
            DB::purge('shop_race');
        }
        parent::tearDown();
    }

    public function test_two_confirmations_compete_for_last_unit(): void
    {
        $first = $this->payload();
        $second = $this->payload();
        $this->postJson('/kozmetika/rezervacia', $first)->assertCreated();
        $this->postJson('/kozmetika/rezervacia', $second)->assertCreated();
        $a = ShopReservation::query()->where('idempotency_key', $first['idempotency_key'])->sole();
        $b = ShopReservation::query()->where('idempotency_key', $second['idempotency_key'])->sole();
        $this->startWorker('confirm', ['id' => $a->id, 'price_cents' => 2500]);
        $this->postJson('/api/admin/shop-reservations/'.$b->id.'/confirm', ['seen_price_cents' => 2500])
            ->assertConflict()->assertJsonPath('code', 'not_enough_stock');
        $this->assertWorkerCommitted();
        $this->assertDatabaseHas('shop_products', ['id' => $this->product->id, 'stock_quantity' => 1, 'held_quantity' => 1]);
        $this->assertDatabaseHas('shop_reservations', ['id' => $a->id, 'status' => 'CONFIRMED']);
        $this->assertDatabaseHas('shop_reservations', ['id' => $b->id, 'status' => 'PENDING']);
    }

    public function test_same_public_attempt_reaches_two_connections_but_saves_once(): void
    {
        $payload = $this->payload();
        $this->startWorker('request', $payload);
        $this->postJson('/kozmetika/rezervacia', $payload)->assertOk()->assertJsonPath('code', 'received');
        $this->assertWorkerCommitted();
        $this->assertDatabaseCount('shop_reservations', 1);
        $this->assertDatabaseHas('shop_products', ['id' => $this->product->id, 'stock_quantity' => 1, 'held_quantity' => 0]);
    }

    private function payload(): array
    {
        return ['idempotency_key' => (string) Str::uuid(), 'product_id' => $this->product->id,
            'expected_price_cents' => 2500, 'expected_title' => $this->product->title,
            'quantity' => 1, 'name' => 'Synthetic client', 'phone' => '+421000002041'];
    }

    private function startWorker(string $operation, array $payload): void
    {
        $connectionId = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        $ini = php_ini_loaded_file();
        $this->marker = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bz-shop-race-'.bin2hex(random_bytes(12));
        $this->worker = new Process([PHP_BINARY, ...($ini === false ? [] : ['-c', $ini]),
            base_path('tests/Support/shop-race-worker.php'), (string) $connectionId,
            base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), $this->marker, $operation], base_path(), timeout: 25);
        $this->worker->start();
        $deadline = microtime(true) + 10;
        while (! is_file($this->marker) && microtime(true) < $deadline && $this->worker->isRunning()) {
            usleep(20_000);
        }
        $this->assertFileExists($this->marker, $this->worker->getErrorOutput());
    }

    private function assertWorkerCommitted(): void
    {
        $this->worker->wait();
        $this->assertSame("SAVED\nWAITED\nCOMMITTED\n", str_replace("\r", '', $this->worker->getOutput()), $this->worker->getErrorOutput());
    }
}
