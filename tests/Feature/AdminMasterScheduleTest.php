<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Device;
use App\Models\Service;
use App\Models\SiteInquiry;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminMasterScheduleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $master;

    private User $other;

    private Client $client;

    private Service $laser;

    private Service $brows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->master = User::factory()->create(['role' => UserRole::MASTER]);
        $this->other = User::factory()->create(['role' => UserRole::MASTER]);
        $this->actingAs($this->admin);
        $this->client = Client::query()->create(['full_name' => 'Synthetic Client', 'phone' => '+421000002002', 'status' => 'ACTIVE']);
        $device = Device::query()->create(['name' => 'Synthetic Laser', 'cost' => 0]);
        $this->laser = Service::query()->create([
            'name' => 'Synthetic Laser', 'code' => 'laser-epilation', 'duration_minutes' => 60, 'base_price' => 25,
            'is_active' => true, 'required_device_id' => $device->id,
        ]);
        $this->brows = Service::query()->create([
            'name' => 'Synthetic Brows', 'code' => 'brow-tint-shaping', 'duration_minutes' => 60, 'base_price' => 25, 'is_active' => true,
        ]);
    }

    private function settings(User $user, array $overrides = []): array
    {
        $fresh = $user->fresh();

        return [
            'weekly_schedule' => $fresh->weekly_schedule,
            'exceptions' => $fresh->schedule_exceptions ?? [],
            'schedule_version' => $fresh->schedule_version,
            ...$overrides,
        ];
    }

    private function schedule(User $user, array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->patchJson('/api/admin/users/'.$user->id.'/schedule', $this->settings($user, $overrides));
    }

    private function week(int $isoDay = 1, string $start = '09:00', string $end = '17:00'): array
    {
        $week = array_fill(0, 7, null);
        $week[$isoDay - 1] = ['start' => $start, 'end' => $end];

        return $week;
    }

    private function visit(Service $service, ?User $master, string $startsAt, array $overrides = []): array
    {
        return [
            'client_id' => $this->client->id, 'service_id' => $service->id, 'master_id' => $master?->id,
            'zone' => 'Synthetic', 'starts_at' => $startsAt, 'price' => 25, 'payment_method' => 'CASH',
            'visit_status' => 'SCHEDULED', ...$overrides,
        ];
    }

    public function test_default_unrestricted_and_admin_only_independent_versioned_settings(): void
    {
        $this->assertNull($this->master->weekly_schedule);
        $this->assertNull($this->master->schedule_exceptions);
        $this->assertSame(1, $this->master->schedule_version);
        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->master, '2027-01-17T23:30:00+01:00'))->assertOk();

        $old = $this->settings($this->master);
        $this->schedule($this->master, ['weekly_schedule' => $this->week()])
            ->assertOk()->assertJsonPath('data.schedule_version', 2)->assertJsonPath('data.booking_version', 1);
        $this->patchJson('/api/admin/users/'.$this->master->id.'/schedule', $old)->assertConflict()
            ->assertJsonPath('data.weekly_schedule.0.start', '09:00');
        $this->patchJson('/api/admin/users/'.$this->master->id.'/booking', [
            'is_bookable' => true, 'all_services' => true, 'service_ids' => [], 'booking_version' => 1,
        ])->assertOk()->assertJsonPath('data.booking_version', 2)->assertJsonPath('data.schedule_version', 2);

        $this->actingAs($this->master);
        $this->schedule($this->master, ['weekly_schedule' => null])->assertForbidden();
        $this->schedule($this->other, ['weekly_schedule' => $this->week()])->assertForbidden();
        $this->assertSame(2, $this->master->fresh()->schedule_version);
        $this->assertSame(2, $this->master->fresh()->booking_version);
    }

    public function test_utc_shift_edges_and_existing_master_and_shared_device_overlap(): void
    {
        $this->schedule($this->master, ['weekly_schedule' => $this->week()])->assertOk();
        $this->schedule($this->other, ['weekly_schedule' => $this->week()])->assertOk();
        // Monday in January: 08:00 UTC = 09:00 Bratislava. End exactly at 17:00 is allowed.
        $this->postJson('/api/admin/visits', $this->visit($this->laser, $this->master, '2027-01-18T07:30:00Z'))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/admin/visits', $this->visit($this->laser, $this->master, '2027-01-18T08:00:00Z'))->assertOk();
        $this->postJson('/api/admin/calendar/quick-visit', $this->visit($this->laser, $this->other, '2027-01-18T08:00:00Z'))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/admin/calendar/quick-visit', $this->visit($this->brows, $this->other, '2027-01-18T08:00:00Z'))->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->master, '2027-01-18T08:30:00Z'))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/admin/visits', $this->visit($this->laser, $this->master, '2027-01-18T09:00:00Z'))->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->laser, $this->master, '2027-01-18T15:00:00Z'))->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->laser, $this->master, '2027-01-25T15:30:00Z'))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/admin/visits', $this->visit($this->laser, $this->master, '2027-01-19T10:00:00+01:00'))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
    }

    public function test_exceptions_override_week_and_cover_next_local_date_even_when_week_is_unrestricted(): void
    {
        $this->schedule($this->master, [
            'weekly_schedule' => $this->week(),
            'exceptions' => [
                ['from' => '2027-01-18', 'to' => '2027-01-18', 'type' => 'closed'],
                ['from' => '2027-01-19', 'to' => '2027-01-20', 'type' => 'hours', 'start' => '10:00', 'end' => '14:00'],
            ],
        ])->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->master, '2027-01-18T10:00:00+01:00'))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        foreach (['2027-01-19', '2027-01-20'] as $date) {
            $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->master, $date.'T13:00:00+01:00'))->assertOk();
        }
        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->master, '2027-01-20T14:00:00+01:00'))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');

        $this->schedule($this->other, ['exceptions' => [['from' => '2027-01-19', 'to' => '2027-01-19', 'type' => 'closed']]])->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->other, '2027-01-18T23:30:00+01:00'))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->other, '2027-01-18T23:00:00+01:00'))->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->brows, null, '2027-01-19T12:00:00+01:00'))->assertOk();
    }

    public function test_historical_edit_and_cancellation_remain_allowed_but_rebooking_and_inquiry_validate_schedule(): void
    {
        $payload = $this->visit($this->laser, $this->master, '2027-01-18T10:00:00+01:00');
        $id = $this->postJson('/api/admin/visits', $payload)->assertOk()->json('data.id');
        $this->schedule($this->master, ['weekly_schedule' => $this->week(1, '12:00', '17:00')])->assertOk();

        $this->putJson('/api/admin/visits/'.$id, [...$payload, 'price' => 19, 'master_comment' => 'Old note'])
            ->assertOk()->assertJsonPath('data.price', 19)->assertJsonPath('data.master_id', $this->master->id);
        $this->putJson('/api/admin/visits/'.$id, [...$payload, 'starts_at' => '2027-01-18T11:00:00+01:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->putJson('/api/admin/visits/'.$id, [...$payload, 'visit_status' => 'CANCELED'])->assertOk();
        $this->putJson('/api/admin/visits/'.$id, $payload)->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->assertSame('CANCELED', Visit::query()->findOrFail($id)->visit_status->value);

        $inquiry = new SiteInquiry;
        $inquiry->forceFill([
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('b', 64),
            'service_id' => 'laser-epilation', 'service_name' => 'Laser', 'price_id' => 'item',
            'price_label' => 'Synthetic item', 'price_cents' => 2500, 'name' => 'Synthetic inquiry', 'phone' => '+421000002002',
        ])->save();
        $url = '/api/admin/site-inquiries/'.$inquiry->id.'/visit';
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->assertDatabaseHas('site_inquiries', ['id' => $inquiry->id, 'status' => 'NEW', 'visit_id' => null]);
        $this->postJson($url, [...$payload, 'starts_at' => '2027-01-18T12:00:00+01:00'])->assertOk();
    }

    public function test_dst_boundaries_fail_closed_but_valid_shifts_compare_elapsed_utc(): void
    {
        // Sunday recurring 02:15 is absent in spring and repeated in autumn.
        $this->schedule($this->master, ['weekly_schedule' => $this->week(7, '02:15', '04:00')])->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->master, '2027-03-28T01:15:00Z'))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->master, '2027-10-31T00:15:00Z'))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        foreach (['2027-03-28', '2027-10-31'] as $date) {
            $this->schedule($this->master, ['exceptions' => [['from' => $date, 'to' => $date, 'type' => 'hours', 'start' => '02:15', 'end' => '04:00']]])
                ->assertUnprocessable()->assertJsonValidationErrors('exceptions');
        }
        $this->schedule($this->master, ['exceptions' => [
            ['from' => '2027-03-28', 'to' => '2027-03-28', 'type' => 'hours', 'start' => '01:00', 'end' => '04:00'],
            ['from' => '2027-10-31', 'to' => '2027-10-31', 'type' => 'hours', 'start' => '01:00', 'end' => '04:00'],
        ]])->assertOk();
        // Spring: local 01:30 to 03:30 is 60 real minutes. Fall repeated hour: two adjacent real hours.
        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->master, '2027-03-28T00:30:00Z'))->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->master, '2027-10-31T00:30:00Z'))->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->master, '2027-10-31T01:30:00Z'))->assertOk();
    }

    public function test_rejects_invalid_hours_dates_and_overlapping_exception_ranges(): void
    {
        foreach ([
            $this->week(1, '22:00', '06:00'),
            $this->week(1, '09:00', '09:00'),
        ] as $weekly) {
            $this->schedule($this->master, ['weekly_schedule' => $weekly])->assertUnprocessable()->assertJsonValidationErrors('weekly_schedule');
        }
        $this->schedule($this->master, ['weekly_schedule' => $this->week(1, '25:00', '17:00')])
            ->assertUnprocessable()->assertJsonValidationErrors('weekly_schedule.0.start');
        $this->schedule($this->master, ['weekly_schedule' => [null]])->assertUnprocessable()->assertJsonValidationErrors('weekly_schedule');
        foreach ([
            [['from' => '2027-01-10', 'to' => '2027-01-09', 'type' => 'closed']],
            [['from' => '2027-01-01', 'to' => '2028-01-03', 'type' => 'closed']],
            [['from' => '2027-01-01', 'to' => '2027-01-02', 'type' => 'closed'], ['from' => '2027-01-02', 'to' => '2027-01-03', 'type' => 'closed']],
        ] as $exceptions) {
            $this->schedule($this->master, ['exceptions' => $exceptions])->assertUnprocessable()->assertJsonValidationErrors('exceptions');
        }
        $this->schedule($this->master, ['exceptions' => [['from' => '2027-02-30', 'to' => '2027-03-01', 'type' => 'closed']]])
            ->assertUnprocessable()->assertJsonValidationErrors('exceptions.0.from');
        $this->assertSame(1, $this->master->fresh()->schedule_version);
    }
}
