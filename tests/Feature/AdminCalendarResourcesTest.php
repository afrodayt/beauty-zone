<?php

namespace Tests\Feature;

use App\Enums\ClientStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Models\Client;
use App\Models\Device;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Services\Admin\VisitService;
use Carbon\CarbonImmutable;
use Database\Seeders\CalendarResourcesDemoSeeder;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AdminCalendarResourcesTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $masterOne;

    private User $masterTwo;

    private Device $laserDevice;

    private Device $endospheresDevice;

    private Service $laser;

    private Service $brows;

    private Service $endospheres;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN]));
        $this->client = Client::query()->create([
            'full_name' => 'Synthetic Client',
            'phone' => '+421000000100',
            'status' => ClientStatus::ACTIVE,
        ]);
        $this->masterOne = User::factory()->create(['role' => UserRole::MASTER]);
        $this->masterTwo = User::factory()->create(['role' => UserRole::MASTER]);
        $this->laserDevice = Device::query()->create(['name' => 'Laser', 'cost' => 0]);
        $this->endospheresDevice = Device::query()->create(['name' => 'Endospheres', 'cost' => 0]);
        $this->laser = $this->service('laser', 60, $this->laserDevice);
        $this->brows = $this->service('brows', 45);
        $this->endospheres = $this->service('endospheres', 60, $this->endospheresDevice);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function createEndpoints(): array
    {
        return [
            'visit form' => ['/api/admin/visits'],
            'quick form' => ['/api/admin/calendar/quick-visit'],
        ];
    }

    #[DataProvider('createEndpoints')]
    public function test_two_masters_cannot_use_the_same_laser_at_once(string $endpoint): void
    {
        $this->book($this->laser, $this->masterOne, '2027-01-15T10:00:00+01:00')->assertOk();

        $this->book($this->laser, $this->masterTwo, '2027-01-15T10:30:00+01:00', endpoint: $endpoint)
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.starts_at.0',
                'Аппарат «Laser» уже занят: 15.01.2027 с 10:00 до 11:00. Выберите другое время.'
            );

        $this->assertDatabaseCount('visits', 1);
    }

    #[DataProvider('createEndpoints')]
    public function test_the_configured_device_is_assigned_when_missing_or_wrong(string $endpoint): void
    {
        $this->book($this->laser, $this->masterOne, '2027-01-15T10:00:00+01:00', endpoint: $endpoint)
            ->assertOk()
            ->assertJsonPath('data.device_id', $this->laserDevice->id);

        $wrong = ['device_id' => $this->endospheresDevice->id];
        $this->book($this->laser, $this->masterTwo, '2027-01-15T10:30:00+01:00', $wrong, $endpoint)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('starts_at');
        $this->book($this->laser, $this->masterTwo, '2027-01-15T12:00:00+01:00', $wrong, $endpoint)
            ->assertOk()
            ->assertJsonPath('data.device_id', $this->laserDevice->id);
    }

    #[DataProvider('createEndpoints')]
    public function test_one_master_cannot_overlap_different_treatments(string $endpoint): void
    {
        $this->book($this->laser, $this->masterOne, '2027-01-15T10:00:00+01:00')->assertOk();

        $this->book($this->brows, $this->masterOne, '2027-01-15T10:30:00+01:00', endpoint: $endpoint)
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.starts_at.0',
                'Мастер уже занят: 15.01.2027 с 10:00 до 11:00. Выберите другое время.'
            );
        // Starts earlier and runs into the existing visit.
        $this->book($this->brows, $this->masterOne, '2027-01-15T09:30:00+01:00', endpoint: $endpoint)
            ->assertUnprocessable();
    }

    #[DataProvider('createEndpoints')]
    public function test_laser_overlaps_brows_and_endospheres_of_another_master(string $endpoint): void
    {
        $this->book($this->laser, $this->masterOne, '2027-01-15T10:00:00+01:00', endpoint: $endpoint)->assertOk();
        $this->book($this->brows, $this->masterTwo, '2027-01-15T10:00:00+01:00', endpoint: $endpoint)
            ->assertOk()
            ->assertJsonPath('data.device_id', null);
        $this->book($this->endospheres, $this->masterTwo, '2027-01-15T10:45:00+01:00', endpoint: $endpoint)
            ->assertOk()
            ->assertJsonPath('data.device_id', $this->endospheresDevice->id);
    }

    public function test_adjacent_visits_are_allowed_on_both_sides(): void
    {
        $this->book($this->laser, $this->masterOne, '2027-01-15T10:00:00+01:00')->assertOk();
        $this->book($this->laser, $this->masterTwo, '2027-01-15T11:00:00+01:00')->assertOk();
        $this->book($this->laser, $this->masterOne, '2027-01-15T09:00:00+01:00')->assertOk();
        $this->book($this->laser, $this->masterTwo, '2027-01-15T11:59:00+01:00')->assertUnprocessable();
    }

    public function test_a_long_visit_blocks_until_its_real_end(): void
    {
        $long = $this->service('long', 300, $this->laserDevice);
        $this->book($long, $this->masterOne, '2027-01-15T10:00:00+01:00')->assertOk();

        $this->book($this->laser, $this->masterTwo, '2027-01-15T14:30:00+01:00')->assertUnprocessable();
        $this->book($this->laser, $this->masterTwo, '2027-01-15T15:00:00+01:00')->assertOk();
    }

    public function test_update_checks_conflicts_and_ignores_itself(): void
    {
        $this->book($this->laser, $this->masterOne, '2027-01-15T10:00:00+01:00')->assertOk();
        $id = $this->book($this->laser, $this->masterTwo, '2027-01-15T12:00:00+01:00')->assertOk()->json('data.id');

        $move = fn (Service $service, string $startsAt, array $extra = []): TestResponse => $this->putJson(
            "/api/admin/visits/{$id}",
            $this->payload($service, $this->masterTwo, $startsAt, $extra)
        );

        $move($this->laser, '2027-01-15T10:30:00+01:00', ['device_id' => null])->assertUnprocessable();
        $this->assertSame('2027-01-15 11:00:00', Visit::query()->findOrFail($id)->starts_at->format('Y-m-d H:i:s'));

        $move($this->laser, '2027-01-15T12:15:00+01:00')->assertOk();
        $move($this->brows, '2027-01-15T10:30:00+01:00')->assertOk()->assertJsonPath('data.device_id', null);
        // Back to the laser at the same busy time.
        $move($this->laser, '2027-01-15T10:30:00+01:00')->assertUnprocessable();
    }

    public function test_canceled_and_missed_visits_free_the_time(): void
    {
        foreach ([VisitStatus::CANCELED, VisitStatus::NO_SHOW] as $status) {
            $this->book($this->laser, $this->masterOne, '2027-01-15T10:00:00+01:00', ['visit_status' => $status->value])
                ->assertOk();
        }
        $this->book($this->laser, $this->masterOne, '2027-01-15T10:00:00+01:00')->assertOk();

        // A canceled visit may be saved over a busy time, but not brought back.
        $canceled = Visit::query()->where('visit_status', VisitStatus::CANCELED)->firstOrFail();
        $url = "/api/admin/visits/{$canceled->id}";
        $startsAt = '2027-01-15T10:30:00+01:00';
        $this->putJson($url, $this->payload($this->laser, $this->masterTwo, $startsAt, ['visit_status' => 'CANCELED']))
            ->assertOk();
        $this->putJson($url, $this->payload($this->laser, $this->masterTwo, $startsAt))->assertUnprocessable();
    }

    public function test_unmapped_services_keep_their_optional_device(): void
    {
        $manual = ['device_id' => $this->laserDevice->id];
        $this->book($this->brows, $this->masterOne, '2027-01-15T10:00:00+01:00', $manual)
            ->assertOk()
            ->assertJsonPath('data.device_id', $this->laserDevice->id);
        $this->book($this->laser, $this->masterTwo, '2027-01-15T10:30:00+01:00')->assertUnprocessable();

        // Without a master and a device nothing is occupied.
        $this->book($this->brows, null, '2027-01-15T10:00:00+01:00')->assertOk();
        $this->book($this->brows, null, '2027-01-15T10:00:00+01:00')->assertOk();
    }

    public function test_a_visit_keeps_its_booked_duration(): void
    {
        $id = $this->book($this->laser, $this->masterOne, '2027-01-15T10:00:00+01:00')
            ->assertOk()
            ->assertJsonPath('data.duration_minutes', 60)
            ->json('data.id');
        $this->laser->update(['duration_minutes' => 120]);

        // The longer service does not reach into the next hour of the existing visit.
        $this->book($this->laser, $this->masterTwo, '2027-01-15T11:00:00+01:00')
            ->assertOk()
            ->assertJsonPath('data.duration_minutes', 120);
        $this->change($id, $this->laser, $this->masterOne, '2027-01-15T10:00:00+01:00', ['master_comment' => 'Note'])
            ->assertOk()
            ->assertJsonPath('data.duration_minutes', 60);
        $this->change($id, $this->laser, $this->masterOne, '2027-01-15T09:00:00+01:00')
            ->assertOk()
            ->assertJsonPath('data.duration_minutes', 60);

        $events = $this->getJson('/api/admin/calendar?date=2027-01-15')->assertOk()->json('events');
        $this->assertSame('2027-01-15T09:00:00+00:00', $events[0]['ends_at']);

        // Another service brings its own duration.
        $this->change($id, $this->brows, $this->masterOne, '2027-01-15T09:00:00+01:00')
            ->assertOk()
            ->assertJsonPath('data.duration_minutes', 45);
    }

    public function test_a_visit_keeps_its_device_when_the_service_gets_another_one(): void
    {
        $startsAt = '2027-01-15T10:00:00+01:00';
        $id = $this->book($this->laser, $this->masterOne, $startsAt)->assertOk()->json('data.id');
        $newLaser = Device::query()->create(['name' => 'New laser', 'cost' => 0]);
        $this->requireDevice($this->laser, $newLaser->id)
            ->assertOk()
            ->assertJsonPath('meta.allocated_visits', 0);

        foreach ([[], ['device_id' => null], ['device_id' => $this->endospheresDevice->id]] as $extra) {
            $this->change($id, $this->laser, $this->masterOne, $startsAt, ['price' => 20, ...$extra])
                ->assertOk()
                ->assertJsonPath('data.device_id', $this->laserDevice->id);
        }
        $this->change($id, $this->laser, $this->masterOne, '2027-01-15T10:15:00+01:00')
            ->assertOk()
            ->assertJsonPath('data.device_id', $this->laserDevice->id);

        // Moving to the new device is an explicit choice and is checked.
        $busy = $this->book($this->laser, $this->masterTwo, $startsAt)
            ->assertOk()
            ->assertJsonPath('data.device_id', $newLaser->id)
            ->json('data.id');
        $move = fn (): TestResponse => $this->change(
            $id,
            $this->laser,
            $this->masterOne,
            '2027-01-15T10:15:00+01:00',
            ['device_id' => $newLaser->id]
        );
        $move()->assertUnprocessable();
        $this->deleteJson("/api/admin/visits/{$busy}")->assertOk();
        $move()->assertOk()->assertJsonPath('data.device_id', $newLaser->id);
    }

    public function test_an_update_without_a_device_field_keeps_an_optional_device(): void
    {
        $startsAt = '2027-01-15T10:00:00+01:00';
        $id = $this->book($this->brows, $this->masterOne, $startsAt, ['device_id' => $this->laserDevice->id])
            ->assertOk()
            ->json('data.id');

        $this->change($id, $this->brows, $this->masterOne, $startsAt)
            ->assertOk()
            ->assertJsonPath('data.device_id', $this->laserDevice->id);
        $this->change($id, $this->brows, $this->masterOne, $startsAt, ['device_id' => null])
            ->assertOk()
            ->assertJsonPath('data.device_id', null);
    }

    public function test_visits_that_already_overlap_can_be_edited_but_not_rebooked(): void
    {
        $startsAt = '2027-01-15T10:00:00+01:00';
        $first = $this->storedVisit($this->laser, $this->masterOne, '2027-01-15 09:00:00', $this->laserDevice);
        $this->storedVisit($this->laser, $this->masterTwo, '2027-01-15 09:30:00', $this->laserDevice);

        foreach ([['master_comment' => 'Note'], ['price' => 55], ['visit_status' => 'ARRIVED']] as $extra) {
            $this->change($first->id, $this->laser, $this->masterOne, $startsAt, $extra)->assertOk();
        }
        $this->change($first->id, $this->laser, $this->masterOne, '2027-01-15T10:05:00+01:00')->assertUnprocessable();
        $this->change($first->id, $this->laser, null, $startsAt)->assertUnprocessable();

        // Giving the time up is possible, taking it again is not.
        $this->change($first->id, $this->laser, $this->masterOne, $startsAt, ['visit_status' => 'NO_SHOW'])->assertOk();
        $this->change($first->id, $this->laser, $this->masterOne, $startsAt)->assertUnprocessable();
    }

    public function test_assigning_a_required_device_allocates_unfinished_visits_and_reports_overlaps(): void
    {
        $this->travelTo('2027-01-15 09:30:00');
        $service = $this->service('later-mapped', 60);
        $finished = $this->storedVisit($service, $this->masterOne, '2027-01-15 08:00:00');
        $current = $this->storedVisit($service, $this->masterOne, '2027-01-15 09:00:00');
        $canceled = $this->storedVisit($service, $this->masterOne, '2027-01-15 12:00:00', null, VisitStatus::CANCELED);
        $other = $this->storedVisit($service, $this->masterOne, '2027-01-15 14:00:00', $this->endospheresDevice);
        $laserVisit = $this->storedVisit($this->laser, $this->masterTwo, '2027-01-15 09:45:00', $this->laserDevice);

        $this->requireDevice($service, $this->laserDevice->id)
            ->assertOk()
            ->assertJsonPath('data.required_device_id', $this->laserDevice->id)
            ->assertJsonPath('meta.allocated_visits', 1)
            ->assertJsonPath('meta.conflicting_visits', 2);

        $this->assertSame($this->laserDevice->id, $current->refresh()->device_id);
        $this->assertSame('2027-01-15 09:00:00', $current->starts_at->format('Y-m-d H:i:s'));
        $this->assertNull($finished->refresh()->device_id);
        $this->assertNull($canceled->refresh()->device_id);
        $this->assertSame($this->endospheresDevice->id, $other->refresh()->device_id);

        // The calendar shows the reserved device and marks both sides, also with only one master selected.
        $url = "/api/admin/calendar?date=2027-01-15&master_id={$this->masterOne->id}";
        $events = collect($this->getJson($url)->assertOk()->json('events'))->keyBy('id');
        $this->assertSame('Laser', $events[$current->id]['device_name']);
        $this->assertTrue($events[$current->id]['has_conflict']);
        $this->assertFalse($events[$finished->id]['has_conflict']);
        $this->assertFalse($events->has($laserVisit->id));

        // A canceled visit gets the device when it is booked again.
        $this->change($canceled->id, $service, $this->masterOne, '2027-01-15T13:00:00+01:00')
            ->assertOk()
            ->assertJsonPath('data.device_id', $this->laserDevice->id);
    }

    public function test_required_device_is_changed_only_by_its_own_endpoint(): void
    {
        $originalRevision = $this->getJson("/api/admin/services/{$this->brows->id}")->assertOk()->json('data.revision');
        $this->requireDevice($this->brows, $this->laserDevice->id)
            ->assertOk()
            ->assertJsonPath('data.required_device_id', $this->laserDevice->id)
            ->assertJsonPath('data.duration_minutes', 45)
            ->assertJsonPath('data.revision', $originalRevision);

        $services = collect($this->getJson('/api/admin/meta')->assertOk()->json('services'));
        $this->assertSame($this->laserDevice->id, $services->firstWhere('id', $this->brows->id)['required_device_id']);

        // A full save from a stale form does not undo the assignment.
        $stale = [
            'name' => 'Brows', 'code' => 'brows', 'duration_minutes' => 45, 'base_price' => 0, 'required_device_id' => null, 'revision' => $originalRevision,
        ];
        $this->putJson("/api/admin/services/{$this->brows->id}", $stale)
            ->assertOk()
            ->assertJsonPath('data.name', 'Brows')
            ->assertJsonPath('data.required_device_id', $this->laserDevice->id);

        $this->endospheresDevice->delete();
        foreach ([999999, $this->endospheresDevice->id] as $deviceId) {
            $this->requireDevice($this->brows, $deviceId)
                ->assertUnprocessable()
                ->assertJsonPath('errors.required_device_id.0', 'Выбранный аппарат не найден или удалён.');
        }
        $this->patchJson("/api/admin/services/{$this->brows->id}/required-device", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('required_device_id');
        $this->assertSame($this->laserDevice->id, $this->brows->refresh()->required_device_id);

        $this->requireDevice($this->brows, null)->assertOk()->assertJsonPath('data.required_device_id', null);
    }

    public function test_a_deleted_optional_device_cannot_be_booked(): void
    {
        $startsAt = '2027-01-15T10:00:00+01:00';
        $id = $this->book($this->brows, $this->masterOne, $startsAt, ['device_id' => $this->laserDevice->id])
            ->assertOk()
            ->json('data.id');
        $this->laserDevice->delete();
        $deleted = ['device_id' => $this->laserDevice->id];

        $this->book($this->brows, $this->masterTwo, $startsAt, $deleted)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('device_id');
        // An existing visit can still get a note, but has to leave the device to be moved.
        $this->change($id, $this->brows, $this->masterOne, $startsAt, [...$deleted, 'master_comment' => 'Note'])->assertOk();
        $this->change($id, $this->brows, $this->masterOne, '2027-01-15T12:00:00+01:00', $deleted)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('device_id');
        $this->change($id, $this->brows, $this->masterOne, '2027-01-15T12:00:00+01:00', ['device_id' => null])->assertOk();
    }

    public function test_a_device_required_by_a_service_cannot_be_deleted(): void
    {
        $this->deleteJson("/api/admin/devices/{$this->laserDevice->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('device');
        $this->assertNotSoftDeleted($this->laserDevice);

        // Deleted in some other way: refuse the booking instead of leaving it without a device.
        $this->laserDevice->delete();
        $this->book($this->laser, $this->masterOne, '2027-01-15T10:00:00+01:00')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('device_id');
    }

    public function test_validation_messages_are_russian(): void
    {
        $this->postJson('/api/admin/calendar/quick-visit', [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.client_id.0', 'Заполните поле «Клиент».');
    }

    public function test_calendar_day_is_the_local_day(): void
    {
        $lateBefore = $this->visitAt('2027-07-14T21:30:00Z', $this->brows); // 23:30 on the 14th, until 00:15
        $endedBefore = $this->visitAt('2027-07-14T21:15:00Z', $this->brows); // ends exactly at midnight
        $early = $this->visitAt('2027-07-14T22:30:00Z', $this->brows); // 00:30 on the 15th
        $late = $this->visitAt('2027-07-15T21:59:00Z', $this->brows); // 23:59 on the 15th
        $next = $this->visitAt('2027-07-15T22:00:00Z', $this->brows); // 00:00 on the 16th

        $this->assertSame([$lateBefore, $early, $late], $this->calendarIds('day', '2027-07-15'));
        $this->assertSame([$endedBefore, $lateBefore], $this->calendarIds('day', '2027-07-14'));
        $this->assertSame([$late, $next], $this->calendarIds('day', '2027-07-16'));
    }

    public function test_calendar_boundaries_follow_dst(): void
    {
        $this->assertCalendarPeriod('day', '2027-03-28', '2027-03-27T23:00:00+00:00', '2027-03-28T21:59:59+00:00');
        $this->assertCalendarPeriod('day', '2027-10-31', '2027-10-30T22:00:00+00:00', '2027-10-31T22:59:59+00:00');
        $this->assertCalendarPeriod('week', '2027-03-28', '2027-03-21T23:00:00+00:00', '2027-03-28T21:59:59+00:00');
        $this->assertCalendarPeriod('week', '2027-10-27', '2027-10-24T22:00:00+00:00', '2027-10-31T22:59:59+00:00');
    }

    /**
     * @return array<string, array{string, string}> starts of the visit carried in and of its earlier neighbour
     */
    public static function carriedInOverlaps(): array
    {
        return [
            '15:00-01:00 and 14:30-15:30' => ['2027-01-15T15:00:00+01:00', '2027-01-15T14:30:00+01:00'],
            // The neighbour starts more than the longest duration before midnight.
            '14:30-00:30 and 13:45-14:45' => ['2027-01-15T14:30:00+01:00', '2027-01-15T13:45:00+01:00'],
        ];
    }

    #[DataProvider('carriedInOverlaps')]
    public function test_calendar_marks_an_overlap_with_a_visit_carried_in(string $carriedInAt, string $neighbourAt): void
    {
        $long = $this->service('long', Service::MAX_DURATION_MINUTES);
        $toUtc = static fn (string $time): string => (new CarbonImmutable($time))->utc()->format('Y-m-d H:i:s');
        $carriedIn = $this->storedVisit($long, $this->masterOne, $toUtc($carriedInAt), $this->laserDevice);
        $this->storedVisit($this->laser, $this->masterTwo, $toUtc($neighbourAt), $this->laserDevice);

        // The neighbour itself ended the day before and is not shown.
        $events = $this->getJson('/api/admin/calendar?date=2027-01-16')->assertOk()->json('events');
        $this->assertSame([$carriedIn->id], array_column($events, 'id'));
        $this->assertTrue($events[0]['has_conflict']);
    }

    public function test_a_lost_race_is_a_conflict_not_a_server_error(): void
    {
        $cause = new PDOException("Record has changed since last read in table 'visits'; try restarting transaction");
        $cause->errorInfo = ['HY000', 1020, 'Record has changed since last read'];
        $this->mock(VisitService::class)
            ->shouldReceive('create')
            ->andThrow(new DeadlockException($cause->getMessage(), 0, $cause));

        $this->book($this->laser, $this->masterOne, '2027-01-15T10:00:00+01:00')
            ->assertConflict()
            ->assertJsonPath('code', 'concurrent_update');
    }

    public function test_calendar_week_includes_early_monday_and_late_sunday(): void
    {
        $this->visitAt('2027-07-11T21:00:00Z', $this->brows); // Sunday 23:00 of the previous week, until 23:45
        $monday = $this->visitAt('2027-07-11T22:30:00Z', $this->brows); // Monday 00:30
        $sunday = $this->visitAt('2027-07-18T21:30:00Z', $this->brows); // Sunday 23:30
        $this->visitAt('2027-07-18T22:00:00Z', $this->brows); // next Monday 00:00

        $this->assertSame([$monday, $sunday], $this->calendarIds('week', '2027-07-14'));
    }

    public function test_default_calendar_day_is_the_local_today(): void
    {
        $this->travelTo('2027-07-14 22:30:00');

        $this->getJson('/api/admin/calendar')->assertOk()->assertJsonPath('from_utc', '2027-07-14T22:00:00+00:00');
    }

    public function test_overlap_is_checked_in_real_time_across_dst(): void
    {
        // 02:30 happens twice on this night; the second one is an hour later.
        $this->book($this->laser, $this->masterOne, '2027-10-31T02:30:00+02:00')->assertOk();
        $this->book($this->laser, $this->masterTwo, '2027-10-31T02:30:00+01:00')->assertOk();
        $this->book($this->laser, $this->masterTwo, '2027-10-31T02:00:00+01:00')->assertUnprocessable();
    }

    public function test_demo_seeder_is_idempotent(): void
    {
        $this->seed(CalendarResourcesDemoSeeder::class);
        $counts = fn (): array => array_map(
            static fn (string $model): int => $model::query()->count(),
            [User::class, Client::class, Device::class, Service::class, Visit::class]
        );
        $first = $counts();
        $this->travel(3)->days();
        $this->seed(CalendarResourcesDemoSeeder::class);

        $this->assertSame($first, $counts());
        $this->assertSame(2, User::query()->where('email', 'like', 'test-master-%@example.test')->count());
        $this->assertSame(4, Visit::query()->count());
        $this->assertNotNull(Service::query()->where('code', 'test-laser')->firstOrFail()->required_device_id);
        $this->assertNull(Service::query()->where('code', 'test-brows')->firstOrFail()->required_device_id);
    }

    public function test_demo_seeder_refuses_production(): void
    {
        $this->app['env'] = 'production';

        $this->assertSeederRefuses();
    }

    public function test_demo_seeder_changes_nothing_on_a_collision(): void
    {
        $service = $this->service('test-brows', 30);
        $this->assertSeederRefuses();

        // Neither revives a deleted record nor works around it.
        $service->delete();
        $this->assertSeederRefuses();
        $this->assertSoftDeleted($service);
        $service->forceDelete();

        $this->client->update(['phone' => '+421000000003']);
        $this->assertSeederRefuses();
        $this->assertSame('Synthetic Client', $this->client->refresh()->full_name);
    }

    public function test_demo_seeder_accepts_only_disposable_databases(): void
    {
        $directory = storage_path('framework/testing');
        $name = 'guard-'.uniqid();
        $files = [
            'allowed' => "{$directory}/disposable-{$name}.sqlite",
            'other name' => "{$directory}/{$name}.sqlite",
            'other place' => sys_get_temp_dir()."/disposable-{$name}.sqlite",
        ];
        $refused = [];

        try {
            foreach ($files as $label => $file) {
                touch($file);
                config(['database.connections.demo_guard' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
                DB::purge('demo_guard');

                try {
                    CalendarResourcesDemoSeeder::ensureDisposable(DB::connection('demo_guard'));
                } catch (RuntimeException) {
                    $refused[] = $label;
                }
            }
        } finally {
            DB::purge('demo_guard');
            array_map(unlink(...), array_filter($files, is_file(...)));
        }

        $this->assertSame(['other name', 'other place'], $refused);

        // Refused by the driver alone, without connecting.
        config(['database.connections.demo_guard' => ['driver' => 'mysql', 'host' => 'invalid.test', 'database' => 'x', 'prefix' => '']]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('a mysql connection');
        CalendarResourcesDemoSeeder::ensureDisposable(DB::connection('demo_guard'));
    }

    private function assertSeederRefuses(): void
    {
        $counts = static fn (): array => array_map(
            static fn (string $table): int => DB::table($table)->count(),
            ['users', 'clients', 'devices', 'services', 'visits']
        );
        $before = $counts();

        try {
            (new CalendarResourcesDemoSeeder)->run($this->app->make(VisitService::class));
            $this->fail('The demo seeder must refuse.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Nothing was changed.', $exception->getMessage());
        }

        $this->assertSame($before, $counts());
    }

    private function requireDevice(Service $service, ?int $deviceId): TestResponse
    {
        return $this->patchJson("/api/admin/services/{$service->id}/required-device", ['required_device_id' => $deviceId]);
    }

    /**
     * Stored past the checks, like visits made before them. Time in UTC.
     */
    private function storedVisit(
        Service $service,
        ?User $master,
        string $startsAt,
        ?Device $device = null,
        VisitStatus $status = VisitStatus::SCHEDULED
    ): Visit {
        return Visit::query()->create([
            ...$this->payload($service, $master, $startsAt),
            'duration_minutes' => $service->duration_minutes,
            'device_id' => $device?->id,
            'visit_status' => $status,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function change(int $id, Service $service, ?User $master, string $startsAt, array $extra = []): TestResponse
    {
        return $this->putJson("/api/admin/visits/{$id}", $this->payload($service, $master, $startsAt, $extra));
    }

    private function service(string $code, int $minutes, ?Device $device = null): Service
    {
        return Service::query()->create([
            'name' => $code,
            'code' => $code,
            'duration_minutes' => $minutes,
            'base_price' => 0,
            'is_active' => true,
            'required_device_id' => $device?->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payload(Service $service, ?User $master, string $startsAt, array $extra = []): array
    {
        return [
            'client_id' => $this->client->id,
            'service_id' => $service->id,
            'master_id' => $master?->id,
            'zone' => 'Test',
            'starts_at' => $startsAt,
            'price' => 10,
            'payment_method' => PaymentMethod::CASH->value,
            'visit_status' => VisitStatus::SCHEDULED->value,
            ...$extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function book(
        Service $service,
        ?User $master,
        string $startsAt,
        array $extra = [],
        string $endpoint = '/api/admin/visits'
    ): TestResponse {
        return $this->postJson($endpoint, $this->payload($service, $master, $startsAt, $extra));
    }

    private function visitAt(string $startsAt, Service $service): int
    {
        return $this->book($service, null, $startsAt)->assertOk()->json('data.id');
    }

    /**
     * @return list<int>
     */
    private function calendarIds(string $view, string $date): array
    {
        return $this->getJson("/api/admin/calendar?view={$view}&date={$date}")->assertOk()->json('events.*.id');
    }

    private function assertCalendarPeriod(string $view, string $date, string $from, string $to): void
    {
        $this->getJson("/api/admin/calendar?view={$view}&date={$date}")
            ->assertOk()
            ->assertJsonPath('from_utc', $from)
            ->assertJsonPath('to_utc', $to);
    }
}
