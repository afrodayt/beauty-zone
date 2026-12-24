<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\SiteInquiry;
use App\Models\SitePromotion;
use App\Models\User;
use App\Services\Admin\SitePromotionService;
use App\Services\Site\PromotionPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Concerns\UsesPublicInquiryCapacity;
use Tests\Concerns\UsesSitePrices;
use Tests\Support\RaceDatabase;
use Tests\TestCase;

/**
 * Promotions, the regular price and public inquiries changed at the same moment by two real connections.
 * Only on the dedicated disposable BZ_RACE_* database.
 */
class SitePromotionRaceTest extends TestCase
{
    use UsesPublicInquiryCapacity;
    use UsesSitePrices;

    private const URL = '/api/admin/site-promotions';

    private bool $ownsDatabase = false;

    private ?Process $worker = null;

    private ?string $marker = null;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        if (! RaceDatabase::isConfigured()) {
            $this->markTestSkipped('Needs a disposable local MariaDB or MySQL database (BZ_RACE_*).');
        }
        RaceDatabase::connect();
        if (DB::select('show tables') !== []) {
            throw new RuntimeException('The race database is not empty. No changes were made.');
        }
        $this->ownsDatabase = true;
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->usePublicInquiryCapacity();
        $this->usePrices([['id' => 'test-face', 'service_id' => 'hifu', 'label' => 'Testovacia položka', 'price_cents' => 12000]]);
        $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN]));
        $this->today = PromotionPeriod::localDate(CarbonImmutable::now());
    }

    protected function tearDown(): void
    {
        $this->worker?->stop(0);
        if ($this->marker !== null && is_file($this->marker)) {
            unlink($this->marker);
        }
        if ($this->ownsDatabase) {
            DB::purge('race');
            Schema::dropAllTables();
            DB::purge('race');
        }
        parent::tearDown();
    }

    public function test_two_different_promotions_of_one_item_only_the_first_is_saved(): void
    {
        $this->startWorker('create', $this->workerPromotion((string) Str::uuid(), 9000));
        $this->postJson(self::URL, $this->newPromotion())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('price_id');
        $this->assertWorkerCommitted();
        $this->assertSame(9000, SitePromotion::query()->sole()->promo_price_cents);
    }

    public function test_the_same_create_sent_twice_at_once_is_saved_once(): void
    {
        $payload = $this->newPromotion();
        $this->startWorker('create', $this->workerPromotion($payload['idempotency_key'], 9900));
        $this->postJson(self::URL, $payload)->assertOk()->assertJsonPath('data.promo_price_cents', 9900);
        $this->assertWorkerCommitted();
        $this->assertSame(1, SitePromotion::query()->count());
    }

    public function test_a_promotion_waits_for_a_regular_price_change_and_is_refused(): void
    {
        $this->startWorker('price', ['price_id' => 'test-face', 'set' => ['price_cents' => 10000]]);
        $this->postJson(self::URL, $this->newPromotion())
            ->assertStatus(409)
            ->assertJsonPath('code', 'regular_price_changed')
            ->assertJsonPath('price.price_cents', 10000);
        $this->assertWorkerCommitted();
        $this->assertSame(0, SitePromotion::query()->count());
    }

    public function test_switching_on_waits_for_a_regular_price_change_and_is_refused(): void
    {
        $promotion = $this->promotion();
        app(SitePromotionService::class)->setEnabled($promotion->id, false, 1);

        $this->startWorker('price', ['price_id' => 'test-face', 'set' => ['price_cents' => 20000]]);
        $this->postJson(self::URL.'/'.$promotion->id.'/enable', ['lock_version' => 2, 'expected_regular_price_cents' => 12000])
            ->assertStatus(409)
            ->assertJsonPath('code', 'regular_price_changed');
        $this->assertWorkerCommitted();
        $this->assertFalse($promotion->refresh()->is_enabled);
    }

    public function test_an_inquiry_waits_for_a_promotion_being_switched_off_and_asks_to_confirm(): void
    {
        $this->startWorker('disable', ['id' => $this->promotion()->id]);
        $this->postJson('/objednavka', $this->inquiry(9900))
            ->assertStatus(409)
            ->assertJsonPath('code', 'price_changed')
            ->assertJsonPath('price.priceCents', 12000)
            ->assertJsonMissingPath('price.promotion');
        $this->assertWorkerCommitted();
        $this->assertSame(0, SiteInquiry::query()->count());
    }

    public function test_an_inquiry_waits_for_an_item_being_hidden_and_is_refused(): void
    {
        $this->promotion();
        $this->startWorker('price', ['price_id' => 'test-face', 'set' => ['is_hidden' => true]]);
        $this->postJson('/objednavka', $this->inquiry(9900))->assertUnprocessable()->assertJsonValidationErrors('price_id');
        $this->assertWorkerCommitted();
        $this->assertSame(0, SiteInquiry::query()->count());
    }

    public function test_an_inquiry_waits_for_a_promotion_being_created_and_asks_to_confirm(): void
    {
        $this->startWorker('create', $this->workerPromotion((string) Str::uuid(), 9900));
        $this->postJson('/objednavka', $this->inquiry(12000))
            ->assertStatus(409)
            ->assertJsonPath('price.priceCents', 9900)
            ->assertJsonPath('price.promotion.endsOn', $this->today);
        $this->assertWorkerCommitted();
    }

    public function test_switching_off_waits_for_an_inquiry_that_keeps_its_confirmed_price(): void
    {
        $promotion = $this->promotion();
        $this->startWorker('inquiry', $this->inquiry(9900));
        $this->postJson(self::URL.'/'.$promotion->id.'/disable', ['lock_version' => 1])->assertOk();
        $this->assertWorkerCommitted();
        $this->assertFalse($promotion->refresh()->is_enabled);
        $this->assertSnapshot(9900, 12000);
    }

    public function test_an_inquiry_waits_for_a_regular_price_change_and_saves_both_prices_as_they_are_then(): void
    {
        $this->promotion();
        $this->startWorker('price', ['price_id' => 'test-face', 'set' => ['price_cents' => 13000]]);
        $this->postJson('/objednavka', $this->inquiry(9900))->assertCreated();
        $this->assertWorkerCommitted();
        $this->assertSnapshot(9900, 13000);
    }

    public function test_the_same_inquiry_sent_twice_at_once_is_saved_once_with_both_prices(): void
    {
        $this->promotion();
        $payload = $this->inquiry(9900);
        $this->startWorker('inquiry', $payload);
        $this->postJson('/objednavka', $payload)->assertOk();
        $this->assertWorkerCommitted();
        $this->assertSnapshot(9900, 12000);
    }

    /* ----- Helpers ----- */

    private function assertSnapshot(int $cents, int $regularCents): void
    {
        $inquiry = SiteInquiry::query()->sole();
        $this->assertSame([$cents, $regularCents], [$inquiry->price_cents, $inquiry->regular_price_cents]);
    }

    private function promotion(): SitePromotion
    {
        $payload = $this->workerPromotion((string) Str::uuid(), 9900);

        return app(SitePromotionService::class)->create($payload['price_id'], $payload['data'], $payload['key']);
    }

    private function workerPromotion(string $key, int $cents): array
    {
        return ['key' => $key, 'price_id' => 'test-face', 'data' => [
            'promo_price_cents' => $cents, 'expected_regular_price_cents' => 12000,
            'starts_on' => $this->today, 'ends_on' => $this->today,
        ]];
    }

    private function newPromotion(): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(), 'price_id' => 'test-face', 'promo_price' => '99',
            'expected_regular_price_cents' => 12000, 'starts_on' => $this->today, 'ends_on' => $this->today,
        ];
    }

    private function inquiry(int $expectedCents): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(), 'service_id' => 'hifu', 'price_id' => 'test-face',
            'expected_price_cents' => $expectedCents, 'expected_price_label' => 'Testovacia položka',
            'name' => 'Synthetic visitor', 'phone' => '+421900000002',
            'preferred_date' => CarbonImmutable::parse($this->today)->addWeeks(2)->toDateString(), 'comment' => null,
        ];
    }

    private function startWorker(string $operation, array $payload): void
    {
        $id = DB::selectOne('select connection_id() as id')->id;
        $this->marker = storage_path('framework/testing/bz-promotion-race-'.bin2hex(random_bytes(12)));
        $ini = php_ini_loaded_file();
        $this->worker = new Process([PHP_BINARY, ...($ini === false ? [] : ['-c', $ini]),
            base_path('tests/Support/promotion-race-worker.php'), (string) $id,
            base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), $this->marker, $operation], base_path(), timeout: 60);
        $this->worker->start();
        $deadline = microtime(true) + 10;
        while (! is_file($this->marker)) {
            if (! $this->worker->isRunning() || microtime(true) > $deadline) {
                $this->fail('The other request failed: '.$this->worker->getOutput().$this->worker->getErrorOutput());
            }
            usleep(25_000);
            clearstatcache(true, $this->marker);
        }
    }

    private function assertWorkerCommitted(): void
    {
        $this->worker->wait();
        $this->assertSame("SAVED\nWAITED\nCOMMITTED\n", str_replace("\r", '', $this->worker->getOutput()), $this->worker->getErrorOutput());
    }
}
