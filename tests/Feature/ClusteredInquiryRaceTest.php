<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Device;
use App\Models\Service;
use App\Models\User;
use App\Services\Site\InquiryWeekLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\RaceDatabase;
use Tests\TestCase;

/** Real two-connection barriers, only on the dedicated disposable BZ_RACE_* database. */
class ClusteredInquiryRaceTest extends TestCase
{
    private bool $ownsDatabase = false;

    private ?Process $worker = null;

    private ?string $marker = null;

    private User $master;

    private CarbonImmutable $week;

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
        $device = Device::query()->create(['name' => 'Test laser', 'cost' => 0]);
        Service::query()->create(['name' => 'Laser', 'code' => 'laser-epilation', 'duration_minutes' => 60, 'base_price' => 1, 'required_device_id' => $device->id]);
        $this->master = User::factory()->create(['role' => UserRole::MASTER]);
        $this->master->forceFill(['weekly_schedule' => array_fill(0, 7, ['start' => '09:00', 'end' => '10:00'])])->save();
        $this->week = InquiryWeekLock::monday(CarbonImmutable::now('Europe/Bratislava')->addWeeks(2));
        // Force initial-row absence in this disposable database to exercise the dynamic mutex race.
        DB::table('site_inquiry_weeks')->whereIn('week_start', [$this->week->toDateString(), $this->week->addWeek()->toDateString()])->delete();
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

    private function payload(int $day): array
    {
        return ['idempotency_key' => (string) Str::uuid(), 'service_id' => 'laser-epilation', 'price_id' => null, 'expected_price_cents' => null, 'expected_price_label' => null, 'name' => 'Synthetic visitor', 'phone' => '+421900000002', 'preferred_date' => $this->week->addDays($day)->toDateString(), 'comment' => null];
    }

    private function startWorker(array $payload): void
    {
        $id = DB::selectOne('select connection_id() as id')->id;
        $this->marker = storage_path('framework/testing/bz-inquiry-race-'.bin2hex(random_bytes(12)));
        $ini = php_ini_loaded_file();
        $this->worker = new Process([PHP_BINARY, ...($ini === false ? [] : ['-c', $ini]), base_path('tests/Support/inquiry-race-worker.php'), (string) $id, base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), $this->marker], base_path(), timeout: 60);
        $this->worker->start();
        $deadline = microtime(true) + 10;
        while (! is_file($this->marker)) {
            if (! $this->worker->isRunning() || microtime(true) > $deadline) {
                $this->fail('First request failed: '.$this->worker->getOutput().$this->worker->getErrorOutput());
            }
            usleep(25_000);
            clearstatcache(true, $this->marker);
        }
    }

    private function proveBarrier(int $count): void
    {
        $this->worker->wait();
        $this->assertSame("ACCEPTED\nWAITED\nCOMMITTED\n", str_replace("\r", '', $this->worker->getOutput()), $this->worker->getErrorOutput());
        $this->assertDatabaseCount('site_inquiries', $count);
        $this->assertDatabaseCount('visits', 0);
    }

    public function test_two_first_different_days_cannot_both_win_when_first_has_capacity(): void
    {
        $this->master->forceFill(['weekly_schedule' => array_fill(0, 7, ['start' => '09:00', 'end' => '11:00'])])->save();
        $this->startWorker($this->payload(2));
        $this->postJson('/objednavka', $this->payload(4))->assertUnprocessable()->assertJsonValidationErrors('preferred_date');
        $this->proveBarrier(1);
    }

    public function test_two_requests_competing_for_last_capacity_only_one_wins(): void
    {
        $this->startWorker($this->payload(2));
        $this->postJson('/objednavka', $this->payload(2))->assertUnprocessable()->assertJsonValidationErrors('preferred_date');
        $this->proveBarrier(1);
    }

    public function test_same_key_waiting_on_last_capacity_replays_before_validation(): void
    {
        $payload = $this->payload(2);
        $this->startWorker($payload);
        $this->postJson('/objednavka', $payload)->assertOk()->assertJsonPath('code', 'received');
        $this->proveBarrier(1);
    }

    public function test_adjacent_weeks_keep_independent_clusters(): void
    {
        $this->startWorker($this->payload(2));
        $this->postJson('/objednavka', $this->payload(9))->assertCreated();
        $this->proveBarrier(2);
    }
}
