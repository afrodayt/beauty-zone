<?php

namespace Tests\Feature;

use App\DTO\Admin\VisitData;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\Device;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Services\Admin\VisitService;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\RaceDatabase;
use Tests\TestCase;

/**
 * Two real connections book the same laser at the same time. Skipped unless a disposable local MariaDB or MySQL
 * is given; the database must be empty and is emptied again after every test:
 *
 *   BZ_RACE_PORT=<port> BZ_RACE_DATABASE=bz_race_<name> BZ_RACE_USERNAME=<user> BZ_RACE_PASSWORD=<password> \
 *     php vendor/bin/phpunit --filter VisitRaceTest
 *
 * Optional: BZ_RACE_HOST (127.0.0.1), BZ_RACE_DRIVER (mariadb or mysql).
 */
class VisitRaceTest extends TestCase
{
    private const STARTS_AT = '2027-01-15T09:00:00Z';

    private bool $ownsDatabase = false;

    private ?Process $worker = null;

    private ?string $workerReadyPath = null;

    private Service $laser;

    /** @var array<string, mixed> */
    private array $workerVisit;

    protected function setUp(): void
    {
        parent::setUp();

        if (! RaceDatabase::isConfigured()) {
            $this->markTestSkipped('Needs a disposable MariaDB or MySQL database (BZ_RACE_*).');
        }

        RaceDatabase::connect();

        if (DB::select('show tables') !== []) {
            throw new RuntimeException('The race database is not empty. Drop and create it again; nothing was changed.');
        }

        $this->ownsDatabase = true;
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $device = Device::query()->create(['name' => 'Laser', 'cost' => 0]);
        $this->laser = Service::query()->create([
            'name' => 'Laser', 'code' => 'laser', 'duration_minutes' => 60, 'base_price' => 0, 'required_device_id' => $device->id,
        ]);
        // Committed before any test transaction starts: the worker must see its master and client.
        $this->workerVisit = $this->visit();
        $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN]));
    }

    protected function tearDown(): void
    {
        $this->worker?->stop(0);
        if ($this->workerReadyPath !== null && is_file($this->workerReadyPath)) {
            unlink($this->workerReadyPath);
        }

        if ($this->ownsDatabase) {
            // A new connection: the old one may still be inside a transaction.
            DB::purge('race');
            Schema::dropAllTables();
            DB::purge('race');
        }

        parent::tearDown();
    }

    public function test_the_second_of_two_requests_gets_a_validation_error(): void
    {
        $visit = $this->visit();
        $this->startWorker();

        $this->postJson('/api/admin/visits', $visit)->assertUnprocessable()->assertJsonValidationErrors('starts_at');

        $this->assertOnlyTheWorkerBooked();
    }

    public function test_archive_waiting_for_booking_refuses_upcoming_visit(): void
    {
        $this->startWorker();
        $this->deleteJson('/api/admin/clients/'.$this->workerVisit['client_id'])->assertConflict();
        $this->assertOnlyTheWorkerBooked();
        $this->assertDatabaseHas('clients', ['id' => $this->workerVisit['client_id'], 'deleted_at' => null]);
    }

    public function test_booking_waiting_for_a_just_changed_master_schedule_is_refused(): void
    {
        // The schedule editor closes all days, holds the same master lock and commits
        // only after the booking connection is actually observed waiting for it.
        $this->startWorker('schedule');
        $this->postJson('/api/admin/visits', $this->workerVisit)
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->worker->wait();
        $this->assertSame("SCHEDULED\nWAITED\nCOMMITTED\n", str_replace("\r", '', $this->worker->getOutput()), $this->worker->getErrorOutput());
        $this->assertDatabaseCount('visits', 0);
        $master = User::query()->findOrFail($this->workerVisit['master_id']);
        $this->assertSame(2, $master->schedule_version);
        $this->assertSame(array_fill(0, 7, null), $master->weekly_schedule);
    }

    public function test_moving_a_visit_to_a_time_being_booked_gets_a_validation_error(): void
    {
        $visit = $this->visit();
        $id = $this->postJson('/api/admin/visits', [...$visit, 'starts_at' => '2027-01-15T15:00:00Z'])->assertOk()->json('data.id');
        $this->startWorker();

        $this->putJson("/api/admin/visits/{$id}", $visit)->assertUnprocessable()->assertJsonValidationErrors('starts_at');

        $this->assertOnlyTheWorkerBooked();
        $this->assertSame('15:00', Visit::query()->findOrFail($id)->starts_at->format('H:i'));
    }

    public function test_an_outer_transaction_with_an_older_snapshot_is_restarted(): void
    {
        $data = VisitData::fromArray($this->visit());
        $runs = 0;
        $error = null;

        try {
            DB::transaction(function () use ($data, &$runs): void {
                $runs++;
                $seen = Visit::query()->count();

                if ($runs === 1) {
                    $this->assertSame(0, $seen);
                    $this->startWorker();
                }

                app(VisitService::class)->create($data);
            }, 2);
        } catch (ValidationException $exception) {
            $error = $exception;
        }

        $this->assertNotNull($error, 'The visit must be refused as a conflict.');
        $this->assertArrayHasKey('starts_at', $error->errors());
        $this->assertSame($this->hasSnapshotIsolation() ? 2 : 1, $runs);
        $this->assertOnlyTheWorkerBooked();
    }

    public function test_an_outer_transaction_that_cannot_restart_gets_the_original_error(): void
    {
        if (! $this->hasSnapshotIsolation()) {
            $this->markTestSkipped('Needs MariaDB with innodb_snapshot_isolation=ON.');
        }

        $data = VisitData::fromArray($this->visit());
        DB::beginTransaction();
        Visit::query()->count();
        $this->startWorker();

        try {
            app(VisitService::class)->create($data);
            $this->fail('The stale snapshot must be refused.');
        } catch (DeadlockException $exception) {
            $this->assertSame(1020, (int) $exception->getPrevious()->errorInfo[1]);
        }

        DB::rollBack();
        $this->assertSame(0, DB::transactionLevel());

        // The same connection goes on working and now sees the other visit.
        $this->assertOnlyTheWorkerBooked();
        $this->expectException(ValidationException::class);
        app(VisitService::class)->create($data);
    }

    public function test_payment_wins_against_concurrent_visit_client_reassignment(): void
    {
        $visit = $this->postJson('/api/admin/visits', $this->workerVisit)->assertOk()->json('data.id');
        $payment = $this->payment($visit);
        $other = Client::query()->create(['full_name' => 'Other', 'phone' => uniqid()]);
        $this->startWorker('payment', $payment);
        $this->putJson('/api/admin/visits/'.$visit, [...$this->workerVisit, 'client_id' => $other->id])
            ->assertUnprocessable()->assertJsonValidationErrors('client_id');
        $this->assertWorkerCommitted('PAID');
        $this->assertDatabaseHas('payments', ['client_id' => $payment['client_id'], 'visit_id' => $visit]);
        $this->assertDatabaseHas('visits', ['id' => $visit, 'client_id' => $payment['client_id']]);
    }

    public function test_visit_reassignment_wins_against_concurrent_stale_payment(): void
    {
        $visit = $this->postJson('/api/admin/visits', $this->workerVisit)->assertOk()->json('data.id');
        $payment = $this->payment($visit);
        $other = Client::query()->create(['full_name' => 'Other', 'phone' => uniqid()]);
        $this->startWorker('reassign', ['visit_id' => $visit, ...$this->workerVisit, 'client_id' => $other->id]);
        $this->postJson('/api/admin/payments', $payment)->assertUnprocessable()->assertJsonValidationErrors('visit_id');
        $this->assertWorkerCommitted('REASSIGNED');
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('visits', ['id' => $visit, 'client_id' => $other->id]);
    }

    public function test_two_connections_retrying_same_payment_commit_only_one_entry(): void
    {
        $visit = $this->postJson('/api/admin/visits', $this->workerVisit)->assertOk()->json('data.id');
        $payment = $this->payment($visit);
        $this->startWorker('payment', $payment);
        $id = $this->postJson('/api/admin/payments', $payment)->assertSuccessful()->json('data.id');
        $this->assertWorkerCommitted('PAID');
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame((int) $id, Payment::query()->sole()->id);
    }

    public function test_two_connections_retrying_same_expense_commit_only_one_entry(): void
    {
        $expense = ['idempotency_key' => (string) Str::uuid(), 'type' => 'OTHER', 'amount' => 10, 'date' => '2027-01-15'];
        $this->startWorker('expense', $expense);
        $this->postJson('/api/admin/expenses', $expense)->assertSuccessful();
        $this->assertWorkerCommitted('EXPENSE');
        $this->assertDatabaseCount('expenses', 1);
    }

    public function test_two_visits_cannot_take_the_same_last_procedure(): void
    {
        $package = ClientPackage::query()->create(['client_id' => $this->workerVisit['client_id'], 'name' => 'Pack',
            'total_procedures' => 5, 'remaining_procedures' => 1, 'purchased_amount' => 0, 'status' => 'ACTIVE']);
        $deduct = [...$this->workerVisit, 'client_package_id' => $package->id, 'deduct_from_package' => true, 'visit_status' => 'ARRIVED'];
        $this->startWorker('book', $deduct);

        $this->postJson('/api/admin/visits', [...$deduct, 'starts_at' => '2027-01-15T15:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors('client_package_id');

        $this->assertOnlyTheWorkerBooked();
        $this->assertDatabaseCount('package_redemptions', 1);
        $this->assertDatabaseCount('package_operations', 1);
        $this->assertDatabaseHas('client_packages', ['id' => $package->id, 'remaining_procedures' => 0, 'status' => 'EXHAUSTED']);
    }

    public function test_two_connections_assigning_with_the_same_key_save_one_package(): void
    {
        $package = $this->package();
        $this->startWorker('package', $package);
        $id = $this->postJson('/api/admin/client-packages', $package)->assertSuccessful()->json('data.id');
        $this->assertWorkerCommitted('ASSIGNED');
        $this->assertSame($id, ClientPackage::query()->sole()->id);
    }

    public function test_a_second_administrator_assigning_the_same_package_is_warned(): void
    {
        $this->startWorker('package', $this->package());
        $this->postJson('/api/admin/client-packages', $this->package())
            ->assertUnprocessable()->assertJsonValidationErrors('allow_duplicate');
        $this->assertWorkerCommitted('ASSIGNED');
        $this->assertDatabaseCount('client_packages', 1);
    }

    public function test_two_administrators_cannot_pay_one_package_twice(): void
    {
        $payment = $this->packagePayment();
        $this->startWorker('payment', $payment);
        $this->postJson('/api/admin/payments', [...$payment, 'idempotency_key' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $this->assertWorkerCommitted('PAID');
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_a_package_payment_retried_at_the_same_time_is_saved_once(): void
    {
        $payment = $this->packagePayment();
        $this->startWorker('payment', $payment);
        $id = $this->postJson('/api/admin/payments', $payment)->assertSuccessful()->json('data.id');
        $this->assertWorkerCommitted('PAID');
        $this->assertSame($id, Payment::query()->sole()->id);
    }

    public function test_two_cancellations_of_one_visit_return_one_procedure(): void
    {
        $id = $this->postJson('/api/admin/client-packages', $this->package())->assertSuccessful()->json('data.id');
        $body = [...$this->workerVisit, 'client_package_id' => $id, 'deduct_from_package' => true, 'visit_status' => 'ARRIVED'];
        $visit = $this->postJson('/api/admin/visits', $body)->assertOk()->json('data.id');
        $cancel = [...$body, 'visit_status' => 'CANCELED', 'revision' => $this->getJson("/api/admin/visits/{$visit}")->json('data.revision')];
        $this->startWorker('reassign', ['visit_id' => $visit, ...$cancel]);
        $this->putJson("/api/admin/visits/{$visit}", $cancel)->assertOk();
        $this->assertWorkerCommitted('REASSIGNED');
        $this->assertSame(5, ClientPackage::query()->sole()->remaining_procedures);
        $this->assertSame(['DEDUCTED', 'RETURNED'], DB::table('package_operations')->orderBy('id')->pluck('type')->all());
    }

    public function test_a_stale_edit_waiting_for_a_deduction_does_not_undo_it(): void
    {
        $id = $this->postJson('/api/admin/client-packages', $this->package())->assertSuccessful()->json('data.id');
        $plain = [...$this->workerVisit, 'visit_status' => 'ARRIVED'];
        $visit = $this->postJson('/api/admin/visits', $plain)->assertOk()->json('data.id');
        $plain['revision'] = $this->getJson("/api/admin/visits/{$visit}")->json('data.revision');
        $this->startWorker('reassign', ['visit_id' => $visit, ...$plain, 'client_package_id' => $id, 'deduct_from_package' => true]);
        $this->putJson("/api/admin/visits/{$visit}", [...$plain, 'master_comment' => 'stale'])->assertConflict();
        $this->assertWorkerCommitted('REASSIGNED');
        $this->assertSame(4, ClientPackage::query()->sole()->remaining_procedures);
        $this->assertSame(['DEDUCTED'], DB::table('package_operations')->pluck('type')->all());
    }

    private function packagePayment(): array
    {
        $id = $this->postJson('/api/admin/client-packages', $this->package())->assertSuccessful()->json('data.id');

        return [...$this->payment(0), 'visit_id' => null, 'client_package_id' => $id, 'amount' => 100];
    }

    private function package(): array
    {
        return [
            'service_id' => $this->laser->id,
            'purchased_on' => now('Europe/Bratislava')->toDateString(),
            'idempotency_key' => (string) Str::uuid(),
            'client_id' => $this->workerVisit['client_id'],
            'name' => 'Pack',
            'total_procedures' => 5,
            'remaining_procedures' => 5,
            'purchased_amount' => 100,
        ];
    }

    private function payment(int $visit): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'client_id' => $this->workerVisit['client_id'],
            'visit_id' => $visit,
            'amount' => 10,
            'payment_method' => 'CASH',
            'paid_at' => self::STARTS_AT,
        ];
    }

    private function assertWorkerCommitted(string $operation): void
    {
        $this->worker->wait();
        $this->assertSame(
            $operation."\nWAITED\nCOMMITTED\n",
            str_replace("\r", '', $this->worker->getOutput()),
            $this->worker->getErrorOutput()
        );
    }

    private function hasSnapshotIsolation(): bool
    {
        $variable = DB::selectOne("show variables like 'innodb_snapshot_isolation'");

        return $variable?->Value === 'ON';
    }

    /**
     * A visit at the contested time with a master and a client of its own, so only the laser is shared.
     *
     * @return array<string, mixed>
     */
    private function visit(): array
    {
        return [
            'client_id' => Client::query()->create(['full_name' => 'Synthetic', 'phone' => uniqid()])->id,
            'service_id' => $this->laser->id,
            'master_id' => User::factory()->create(['role' => UserRole::MASTER])->id,
            'zone' => 'Race',
            'starts_at' => self::STARTS_AT,
            'price' => 0,
            'payment_method' => 'CASH',
            'visit_status' => 'SCHEDULED',
        ];
    }

    /**
     * Returns when the worker holds the resource lock for a booking or schedule update.
     */
    private function startWorker(string $operation = 'book', ?array $payload = null): void
    {
        $connectionId = DB::selectOne('select connection_id() as id')->id;
        $ini = php_ini_loaded_file();
        $this->workerReadyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bz-race-'.bin2hex(random_bytes(12));
        $this->worker = new Process([
            PHP_BINARY,
            ...($ini === false ? [] : ['-c', $ini]),
            base_path('tests/Support/race-worker.php'),
            (string) $connectionId,
            base64_encode(json_encode($payload ?? $this->workerVisit, JSON_THROW_ON_ERROR)),
            $this->workerReadyPath,
            $operation,
        ], base_path(), timeout: 60);
        $this->worker->start();

        // stdout may be buffered on Windows. The worker writes a marker only after it locks the device.
        $deadline = microtime(true) + 10;
        while (! is_file($this->workerReadyPath)) {
            if (! $this->worker->isRunning() || microtime(true) > $deadline) {
                $this->fail('The worker did not reach its locked operation: '.$this->worker->getOutput().$this->worker->getErrorOutput());
            }
            usleep(25_000);
            clearstatcache(true, $this->workerReadyPath);
        }
    }

    private function assertOnlyTheWorkerBooked(): void
    {
        $this->worker->wait();
        $this->assertSame(
            "BOOKED\nWAITED\nCOMMITTED\n",
            str_replace("\r", '', $this->worker->getOutput()),
            $this->worker->getErrorOutput()
        );
        $this->assertSame(
            [$this->workerVisit['master_id']],
            Visit::query()->where('starts_at', '2027-01-15 09:00:00')->pluck('master_id')->all()
        );
    }
}
