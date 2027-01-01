<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Device;
use App\Models\Service;
use App\Models\SiteInquiry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ClusteredInquiryAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private const WEEK = '2027-01-18';

    private Service $laser;

    private Service $brows;

    private User $a;

    private User $b;

    private Client $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-01-18 08:00:00', 'Europe/Bratislava')->utc());
        $device = Device::query()->create(['name' => 'Test laser', 'cost' => 0]);
        $this->laser = Service::query()->create(['name' => 'Laser', 'code' => 'laser-epilation', 'duration_minutes' => 60, 'base_price' => 20, 'required_device_id' => $device->id]);
        $this->brows = Service::query()->create(['name' => 'Brows', 'code' => 'brow-tint-shaping', 'duration_minutes' => 60, 'base_price' => 20]);
        $week = array_fill(0, 7, ['start' => '09:00', 'end' => '10:00']);
        $this->a = User::factory()->create(['role' => UserRole::MASTER]);
        $this->b = User::factory()->create(['role' => UserRole::MASTER]);
        // Real two-master shifts, one laser device.
        foreach ([$this->a, $this->b] as $master) {
            $master->forceFill(['weekly_schedule' => $week])->save();
        }
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->client = Client::query()->create(['full_name' => 'Synthetic test', 'phone' => '+421900000001', 'status' => 'ACTIVE']);
    }

    private function dates(string $service = 'laser-epilation', string $week = self::WEEK): array
    {
        return $this->getJson('/objednavka/dostupnost?'.http_build_query(['service_id' => $service, 'week' => $week]))
            ->assertOk()->assertJsonStructure(['dates', 'week', 'today', 'max_date'])->json('dates');
    }

    private function payload(string $day, string $service = 'laser-epilation'): array
    {
        return ['idempotency_key' => (string) Str::uuid(), 'service_id' => $service, 'name' => 'Synthetic visitor', 'phone' => '+421900000002', 'preferred_date' => $day];
    }

    private function visit(string $day, ?User $master, Service $service): array
    {
        return ['client_id' => $this->client->id, 'service_id' => $service->id, 'master_id' => $master?->id, 'zone' => 'Test zone', 'starts_at' => $day.'T09:00:00+01:00', 'price' => 20, 'payment_method' => 'CASH', 'visit_status' => 'SCHEDULED'];
    }

    public function test_first_accepted_request_clusters_week_and_shared_laser_opens_nearest_day(): void
    {
        $this->assertSame(['2027-01-18', '2027-01-19', '2027-01-20', '2027-01-21', '2027-01-22', '2027-01-23', '2027-01-24'], $this->dates());
        $first = $this->payload('2027-01-20');
        $this->postJson('/objednavka', $first)->assertCreated();
        $this->assertSame(['2027-01-19', '2027-01-21'], $this->dates()); // one laser, day exhausted
        $this->assertSame(['2027-01-20'], $this->dates('brow-tint-shaping')); // second master, no shared laser
        $this->postJson('/objednavka', $this->payload('2027-01-22'))->assertUnprocessable()->assertJsonValidationErrors('preferred_date');
        $this->postJson('/objednavka', $this->payload('2027-01-20', 'brow-tint-shaping'))->assertCreated();
        $this->postJson('/objednavka', $first)->assertOk(); // replay even now full
        $this->assertSame(['2027-01-19', '2027-01-21'], $this->dates('brow-tint-shaping'));
        $this->assertSame(7, count($this->dates('laser-epilation', '2027-01-25')));
        $this->assertDatabaseCount('visits', 0); // requests never create real appointments
    }

    public function test_pending_day_has_priority_and_last_closed_request_releases_it(): void
    {
        $first = $this->payload('2027-01-20', 'brow-tint-shaping');
        $this->postJson('/objednavka', $first)->assertCreated();
        $this->assertSame(['2027-01-20'], $this->dates('brow-tint-shaping'));
        $inquiry = SiteInquiry::query()->sole();
        $this->actingAs($this->admin)->patchJson('/api/admin/site-inquiries/'.$inquiry->id.'/status', ['expected_status' => 'NEW', 'status' => 'CLOSED'])->assertOk();
        $this->assertCount(7, $this->dates());
        $this->postJson('/objednavka', $first)->assertOk(); // closed retry does not reopen
        $this->assertCount(7, $this->dates());
    }

    public function test_booking_converts_pending_to_actual_once_and_cancellation_releases_capacity(): void
    {
        $this->postJson('/objednavka', $this->payload('2027-01-20', 'brow-tint-shaping'))->assertCreated();
        $inquiry = SiteInquiry::query()->sole();
        $visit = $this->visit('2027-01-20', $this->a, $this->brows);
        $id = $this->actingAs($this->admin)->postJson('/api/admin/site-inquiries/'.$inquiry->id.'/visit', $visit)->assertOk()->json('data.id');
        $this->assertSame(['2027-01-20'], $this->dates('brow-tint-shaping')); // still one master free
        $this->putJson('/api/admin/visits/'.$id, [...$visit, 'visit_status' => 'CANCELED'])->assertOk();
        $this->assertCount(7, $this->dates());
    }

    public function test_manual_visit_anchors_week_and_device_and_qualification_are_respected(): void
    {
        $this->actingAs($this->admin)->postJson('/api/admin/visits', $this->visit('2027-01-20', null, $this->laser))->assertOk();
        $this->assertSame(['2027-01-19', '2027-01-21'], $this->dates());
        $this->assertSame(['2027-01-20'], $this->dates('brow-tint-shaping'));
        $this->a->forceFill(['all_services' => false, 'qualified_service_ids' => [$this->laser->id]])->save();
        $this->b->forceFill(['is_bookable' => false])->save();
        $this->assertSame([], $this->dates('brow-tint-shaping'));
        $this->laser->update(['required_device_id' => null]);
        $this->assertSame([], $this->dates());
        $this->postJson('/objednavka', $this->payload('2027-01-18'))->assertUnprocessable()->assertJsonValidationErrors('preferred_date');
    }

    public function test_completed_arrival_still_anchors_current_week_after_appointment_ends(): void
    {
        $week = array_fill(0, 7, ['start' => '09:00', 'end' => '12:00']);
        foreach ([$this->a, $this->b] as $master) {
            $master->forceFill(['weekly_schedule' => $week])->save();
        }
        $this->actingAs($this->admin)->postJson('/api/admin/visits', [
            ...$this->visit('2027-01-18', $this->a, $this->laser), 'visit_status' => 'ARRIVED',
        ])->assertOk();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-01-18 10:30:00', 'Europe/Bratislava')->utc());
        $this->assertSame(['2027-01-18'], $this->dates());
        // After the same working day closes, choose the nearest future day, not the entire week.
        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-01-18 12:00:00', 'Europe/Bratislava')->utc());
        $this->assertSame(['2027-01-19'], $this->dates());
    }

    public function test_flexible_middle_request_fits_between_two_device_constrained_edges(): void
    {
        $shift = array_fill(0, 7, ['start' => '09:00', 'end' => '11:00']);
        $third = User::factory()->create(['role' => UserRole::MASTER]);
        foreach ([$this->a, $this->b, $third] as $master) {
            $master->forceFill(['weekly_schedule' => $shift])->save();
        }
        $otherDevice = Device::query()->create(['name' => 'Synthetic endosphere', 'cost' => 0]);
        $endosphere = Service::query()->create(['name' => 'Endosphere', 'code' => 'endosphere', 'duration_minutes' => 90,
            'base_price' => 20, 'required_device_id' => $otherDevice->id]);
        $this->laser->update(['duration_minutes' => 90]);
        // Laser is free only 09:00–09:30; Endosphere only 10:30–11:00.
        $this->actingAs($this->admin)->postJson('/api/admin/visits', [
            ...$this->visit('2027-01-20', $this->b, $this->laser), 'starts_at' => '2027-01-20T09:30:00+01:00',
        ])->assertOk();
        $this->postJson('/api/admin/visits', $this->visit('2027-01-20', $third, $endosphere))->assertOk();
        $this->laser->update(['duration_minutes' => 30]);
        $endosphere->update(['duration_minutes' => 30]);
        // Actual visits continue to occupy the machines; only A remains bookable.
        foreach ([$this->b, $third] as $master) {
            $master->forceFill(['is_bookable' => false])->save();
        }
        $this->postJson('/objednavka', $this->payload('2027-01-20'))->assertCreated();
        $this->postJson('/objednavka', $this->payload('2027-01-20', 'endosphere'))->assertCreated();
        // A 60-minute brow procedure fits 09:30–10:30, not at either edge.
        $this->assertSame(['2027-01-20'], $this->dates('brow-tint-shaping'));
        $this->postJson('/objednavka', $this->payload('2027-01-20', 'brow-tint-shaping'))->assertCreated();
        $this->assertDatabaseCount('site_inquiries', 3);
    }

    public function test_unresolved_search_limit_on_anchor_does_not_open_neighboring_dates(): void
    {
        // Existing legacy workload over the guarded search size is unknown, not full.
        for ($i = 0; $i < 257; $i++) {
            DB::table('site_inquiries')->insert(['idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64),
                'service_id' => 'brow-tint-shaping', 'service_name' => 'Synthetic', 'name' => 'Synthetic', 'phone' => '+421900000002',
                'preferred_date' => '2027-01-20', 'status' => 'NEW', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertSame([], $this->dates('brow-tint-shaping'));
        $this->postJson('/objednavka', $this->payload('2027-01-19', 'brow-tint-shaping'))->assertUnprocessable()->assertJsonValidationErrors('preferred_date');
        $this->assertDatabaseCount('site_inquiries', 257);
        $this->assertCount(7, $this->dates('brow-tint-shaping', '2027-01-25'));
    }

    public function test_fragmented_shared_device_gaps_cannot_fit_contiguous_duration(): void
    {
        $week = array_fill(0, 7, ['start' => '09:00', 'end' => '11:00']);
        foreach ([$this->a, $this->b] as $master) {
            $master->forceFill(['weekly_schedule' => $week])->save();
        }
        $this->laser->update(['duration_minutes' => 30]);
        $this->actingAs($this->admin)->postJson('/api/admin/visits', [...$this->visit('2027-01-20', $this->a, $this->laser), 'starts_at' => '2027-01-20T09:30:00+01:00'])->assertOk();
        $this->postJson('/api/admin/visits', [...$this->visit('2027-01-20', $this->b, $this->laser), 'starts_at' => '2027-01-20T10:30:00+01:00'])->assertOk();
        $this->laser->update(['duration_minutes' => 45]);
        $this->assertSame(['2027-01-19', '2027-01-21'], $this->dates());
        $this->postJson('/objednavka', $this->payload('2027-01-20'))->assertUnprocessable()->assertJsonValidationErrors('preferred_date');
    }

    public function test_exceptions_today_future_only_dst_and_read_response_no_personal_data(): void
    {
        $this->postJson('/objednavka', $this->payload('2027-01-20', 'brow-tint-shaping'))->assertCreated();
        $exceptions = [['from' => '2027-01-20', 'to' => '2027-01-20', 'type' => 'closed']];
        foreach ([$this->a, $this->b] as $master) {
            $master->forceFill(['schedule_exceptions' => $exceptions])->save();
        }
        $this->assertSame(['2027-01-19', '2027-01-21'], $this->dates('brow-tint-shaping'));
        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-01-18 09:01:00', 'Europe/Bratislava')->utc());
        $this->assertNotContains('2027-01-18', $this->dates('brow-tint-shaping'));
        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-03-28 00:00:00', 'Europe/Bratislava')->utc());
        foreach ([$this->a, $this->b] as $master) {
            $master->forceFill(['weekly_schedule' => array_fill(0, 7, ['start' => '02:00', 'end' => '04:00']), 'schedule_exceptions' => []])->save();
        }
        $this->assertSame([], $this->dates('brow-tint-shaping', '2027-03-22')); // missing DST boundary
        $locksBefore = DB::table('site_inquiry_weeks')->count();
        $result = $this->getJson('/objednavka/dostupnost?service_id=laser-epilation&week=2027-03-29')->assertOk();
        $this->assertSame(['dates', 'week', 'today', 'max_date'], array_keys($result->json()));
        $this->assertSame($locksBefore, DB::table('site_inquiry_weeks')->count()); // GET is read-only
    }

    public function test_additive_week_migration_preserves_existing_inquiries_and_visits_and_seeds_old_week(): void
    {
        $this->postJson('/objednavka', $this->payload('2027-01-20'))->assertCreated();
        $this->actingAs($this->admin)->postJson('/api/admin/visits', [
            ...$this->visit('2020-01-08', $this->a, $this->brows), 'visit_status' => 'ARRIVED',
        ])->assertOk();
        $before = [DB::table('site_inquiries')->orderBy('id')->get()->toArray(), DB::table('visits')->orderBy('id')->get()->toArray()];
        $migration = require database_path('migrations/2026_12_24_140000_create_site_inquiry_weeks_table.php');
        // Recreate only the new additive schema, simulating upgrade from the previous tables.
        $migration->down();
        $migration->up();
        $after = [DB::table('site_inquiries')->orderBy('id')->get()->toArray(), DB::table('visits')->orderBy('id')->get()->toArray()];
        $this->assertSame(json_encode($before), json_encode($after));
        $this->assertDatabaseHas('site_inquiry_weeks', ['week_start' => '2020-01-06']);
        $this->assertDatabaseHas('site_inquiry_weeks', ['week_start' => '2027-01-18']);
    }

    public function test_null_new_date_rejected_but_legacy_same_key_replayed(): void
    {
        $payload = [...$this->payload('2027-01-20'), 'preferred_date' => null];
        $this->postJson('/objednavka', $payload)->assertUnprocessable()->assertJsonValidationErrors('preferred_date');
        $clean = ['idempotency_key' => $payload['idempotency_key'], 'service_id' => 'laser-epilation', 'price_id' => null, 'expected_price_cents' => null, 'name' => $payload['name'], 'phone' => $payload['phone'], 'preferred_date' => null, 'comment' => null];
        DB::table('site_inquiries')->insert(['idempotency_key' => $payload['idempotency_key'], 'request_hash' => \App\Services\Site\SiteInquiryService::requestHash($clean), 'service_id' => 'laser-epilation', 'service_name' => 'Laser', 'name' => $payload['name'], 'phone' => $payload['phone'], 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson('/objednavka', $payload)->assertOk();
        $this->assertCount(7, $this->dates());
    }

    public function test_unassigned_visit_partly_outside_working_hours_does_not_close_day(): void
    {
        $this->actingAs($this->admin)->postJson('/api/admin/visits', [
            ...$this->visit('2027-01-20', null, $this->brows), 'starts_at' => '2027-01-20T08:30:00+01:00',
        ])->assertOk();
        $this->assertSame(['2027-01-20'], $this->dates('brow-tint-shaping'));
        $this->postJson('/objednavka', $this->payload('2027-01-20', 'brow-tint-shaping'))->assertCreated();
        $this->assertSame(['2027-01-19', '2027-01-21'], $this->dates('brow-tint-shaping'));
        $this->assertDatabaseCount('visits', 1);
    }

    public function test_unqualified_earlier_shift_does_not_close_qualified_partial_visit(): void
    {
        $this->a->forceFill(['all_services' => false, 'qualified_service_ids' => [$this->brows->id]])->save();
        $this->b->forceFill(['all_services' => false, 'qualified_service_ids' => [$this->laser->id], 'weekly_schedule' => array_fill(0, 7, ['start' => '08:00', 'end' => '10:00'])])->save();
        $this->actingAs($this->admin)->postJson('/api/admin/visits', [
            ...$this->visit('2027-01-20', null, $this->brows), 'starts_at' => '2027-01-20T08:30:00+01:00',
        ])->assertOk();
        $this->assertSame(['2027-01-20'], $this->dates('laser-epilation'));
        $this->postJson('/objednavka', $this->payload('2027-01-20'))->assertCreated();
    }

    public function test_manual_visit_outside_all_qualified_hours_keeps_device_busy(): void
    {
        $this->a->forceFill(['all_services' => false, 'qualified_service_ids' => [$this->brows->id]])->save();
        $this->b->forceFill(['all_services' => false, 'qualified_service_ids' => [$this->laser->id], 'weekly_schedule' => array_fill(0, 7, ['start' => '08:00', 'end' => '09:00'])])->save();
        $this->brows->update(['duration_minutes' => 30, 'required_device_id' => $this->laser->required_device_id]);
        $this->actingAs($this->admin)->postJson('/api/admin/visits', [
            ...$this->visit('2027-01-20', null, $this->brows), 'starts_at' => '2027-01-20T08:30:00+01:00',
        ])->assertOk();
        $this->assertSame(['2027-01-19', '2027-01-21'], $this->dates('laser-epilation'));
        $this->assertSame(['2027-01-20'], $this->dates('brow-tint-shaping'));
    }

    public function test_unqualified_later_shift_does_not_extend_fixed_visit_end(): void
    {
        $this->a->forceFill(['all_services' => false, 'qualified_service_ids' => [$this->brows->id]])->save();
        $this->b->forceFill(['all_services' => false, 'qualified_service_ids' => [$this->laser->id], 'weekly_schedule' => array_fill(0, 7, ['start' => '09:00', 'end' => '11:00'])])->save();
        $this->actingAs($this->admin)->postJson('/api/admin/visits', [
            ...$this->visit('2027-01-20', null, $this->brows), 'starts_at' => '2027-01-20T09:30:00+01:00',
        ])->assertOk();
        $this->assertSame(['2027-01-20'], $this->dates('laser-epilation'));
        $this->assertSame(['2027-01-19', '2027-01-21'], $this->dates('brow-tint-shaping'));
    }

    public function test_unassigned_visit_without_qualified_shift_allows_other_services(): void
    {
        $this->a->forceFill(['all_services' => false, 'qualified_service_ids' => [$this->laser->id]])->save();
        $this->b->forceFill(['all_services' => false, 'qualified_service_ids' => [$this->brows->id]])->save();
        $this->actingAs($this->admin)->postJson('/api/admin/visits', $this->visit('2027-01-20', null, $this->brows))->assertOk();
        $this->b->forceFill(['schedule_exceptions' => [['from' => '2027-01-20', 'to' => '2027-01-20', 'type' => 'closed']]])->save();
        $this->assertSame(['2027-01-20'], $this->dates('laser-epilation'));
        $this->assertSame(['2027-01-19', '2027-01-21'], $this->dates('brow-tint-shaping'));
        $this->postJson('/objednavka', $this->payload('2027-01-20'))->assertCreated();
        $this->assertSame(['2027-01-19', '2027-01-21'], $this->dates('laser-epilation'));
    }

    public function test_unassigned_visit_without_qualified_shift_still_blocks_shared_device(): void
    {
        $this->a->forceFill(['all_services' => false, 'qualified_service_ids' => [$this->laser->id]])->save();
        $this->b->forceFill(['all_services' => false, 'qualified_service_ids' => [$this->brows->id]])->save();
        $this->brows->update(['required_device_id' => $this->laser->required_device_id]);
        $this->actingAs($this->admin)->postJson('/api/admin/visits', $this->visit('2027-01-20', null, $this->brows))->assertOk();
        $this->b->forceFill(['schedule_exceptions' => [['from' => '2027-01-20', 'to' => '2027-01-20', 'type' => 'closed']]])->save();
        $this->assertSame(['2027-01-19', '2027-01-21'], $this->dates('laser-epilation'));
        $this->postJson('/objednavka', $this->payload('2027-01-20'))->assertUnprocessable()->assertJsonValidationErrors('preferred_date');
    }
}
