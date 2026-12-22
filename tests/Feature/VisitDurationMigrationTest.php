<?php

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Runs the visits.duration_minutes migration up and down over existing rows, on its own SQLite in-memory
 * connection. Never uses the configured database.
 */
class VisitDurationMigrationTest extends TestCase
{
    private const MIGRATION = '2026_12_22_120000_add_duration_minutes_to_visits_table.php';

    private int $masterId;

    private int $clientId;

    private int $deviceId;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'migration_test',
            'database.connections.migration_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('migration_test');
        $this->travelTo('2027-01-15 12:00:00');

        foreach (glob(database_path('migrations/*.php')) as $file) {
            if (basename($file) < self::MIGRATION) {
                (require $file)->up();
            }
        }

        $this->masterId = DB::table('users')->insertGetId(['name' => 'M', 'email' => 'm@example.test', 'password' => 'x']);
        $this->clientId = DB::table('clients')->insertGetId(['full_name' => 'C', 'phone' => '1']);
        $this->deviceId = DB::table('devices')->insertGetId(['name' => 'Laser']);
    }

    public function test_it_snapshots_duration_and_allocates_only_unfinished_visits(): void
    {
        $laser = $this->service('laser', 90, $this->deviceId);
        $brows = $this->service('brows', 45);
        $broken = $this->service('broken', 0);
        $deletedDevice = DB::table('devices')->insertGetId(['name' => 'Gone', 'deleted_at' => '2027-01-01 00:00:00']);
        $orphan = $this->service('orphan', 30, $deletedDevice);
        $otherDevice = DB::table('devices')->insertGetId(['name' => 'Other']);

        $ids = [
            'going on' => $this->visit($laser, '2027-01-15 10:31:00'),
            'just ended' => $this->visit($laser, '2027-01-15 10:30:00'),
            'overlapping' => $this->visit($laser, '2027-01-15 11:00:00'),
            'canceled' => $this->visit($laser, '2027-01-16 10:00:00', ['visit_status' => 'CANCELED']),
            'deleted' => $this->visit($laser, '2027-01-16 10:00:00', ['deleted_at' => '2027-01-10 00:00:00']),
            'other device' => $this->visit($laser, '2027-01-16 10:00:00', ['device_id' => $otherDevice]),
            'brows' => $this->visit($brows, '2027-01-16 10:00:00'),
            'broken' => $this->visit($broken, '2027-01-16 10:00:00'),
            'orphan' => $this->visit($orphan, '2027-01-16 10:00:00'),
        ];
        $before = $this->visits(['id', 'starts_at', 'master_id', 'visit_status', 'updated_at']);

        $this->migration()->up();

        $this->assertSame([
            'going on' => [90, $this->deviceId],
            'just ended' => [90, null],
            'overlapping' => [90, $this->deviceId],
            'canceled' => [90, null],
            'deleted' => [90, null],
            'other device' => [90, $otherDevice],
            'brows' => [45, null],
            'broken' => [60, null],
            'orphan' => [30, null],
        ], array_map(static function (int $id): array {
            $visit = DB::table('visits')->find($id);

            return [$visit->duration_minutes, $visit->device_id];
        }, $ids));
        $this->assertEquals($before, $this->visits(['id', 'starts_at', 'master_id', 'visit_status', 'updated_at']));

        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('visits', 'duration_minutes'));
        $this->assertSame(count($ids), DB::table('visits')->count());

        $this->migration()->up();
        $this->assertSame(90, DB::table('visits')->find($ids['going on'])->duration_minutes);
    }

    /**
     * What a run that failed after some DDL statements leaves behind on MySQL and MariaDB.
     *
     * @return array<string, array{list<list<string>>}>
     */
    public static function partialRuns(): array
    {
        return [
            'column only' => [[]],
            'column and first index' => [[['master_id', 'starts_at']]],
            'column and second index' => [[['device_id', 'starts_at']]],
            'everything but the data' => [[['master_id', 'starts_at'], ['device_id', 'starts_at']]],
        ];
    }

    /**
     * @param  list<list<string>>  $indexes
     */
    #[DataProvider('partialRuns')]
    public function test_it_finishes_a_run_that_stopped_half_way(array $indexes): void
    {
        $visit = $this->visit($this->service('laser', 90, $this->deviceId), '2027-01-16 10:00:00');
        Schema::table('visits', function (Blueprint $table) use ($indexes): void {
            $table->unsignedSmallInteger('duration_minutes')->default(60);
            foreach ($indexes as $columns) {
                $table->index($columns);
            }
        });

        $this->migration()->up();

        $this->assertTrue(Schema::hasIndex('visits', ['master_id', 'starts_at']));
        $this->assertTrue(Schema::hasIndex('visits', ['device_id', 'starts_at']));
        $this->assertSame(90, DB::table('visits')->find($visit)->duration_minutes);
        $this->assertSame($this->deviceId, DB::table('visits')->find($visit)->device_id);

        // The same for down().
        Schema::table('visits', fn (Blueprint $table) => $table->dropIndex(['master_id', 'starts_at']));
        $this->migration()->down();
        $this->assertFalse(Schema::hasIndex('visits', ['device_id', 'starts_at']));
        $this->assertFalse(Schema::hasColumn('visits', 'duration_minutes'));
        $this->assertTrue(Schema::hasIndex('visits', ['master_id']));
        $this->assertTrue(Schema::hasIndex('visits', ['device_id']));
    }

    public function test_it_stops_before_any_change_when_a_service_is_too_long(): void
    {
        $this->visit($this->service('endless', 601), '2027-01-16 10:00:00');

        try {
            $this->migration()->up();
            $this->fail('The migration must stop.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('nothing was changed', $exception->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('visits', 'duration_minutes'));
    }

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::MIGRATION);
    }

    private function service(string $code, int $minutes, ?int $deviceId = null): int
    {
        return DB::table('services')->insertGetId([
            'name' => $code, 'code' => $code, 'duration_minutes' => $minutes, 'required_device_id' => $deviceId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function visit(int $serviceId, string $startsAt, array $extra = []): int
    {
        return DB::table('visits')->insertGetId([
            'client_id' => $this->clientId,
            'service_id' => $serviceId,
            'master_id' => $this->masterId,
            'zone' => 'Test',
            'starts_at' => $startsAt,
            'price' => 0,
            ...$extra,
        ]);
    }

    /**
     * @param  list<string>  $columns
     * @return list<object>
     */
    private function visits(array $columns): array
    {
        return DB::table('visits')->orderBy('id')->get($columns)->all();
    }
}
