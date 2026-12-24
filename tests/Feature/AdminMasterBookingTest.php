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

class AdminMasterBookingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $a;

    private User $b;

    private Client $client;

    private Service $laser;

    private Service $brows;

    private Service $endosphere;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN, 'name' => 'Synthetic Admin']);
        $this->a = User::factory()->create(['role' => UserRole::MASTER, 'name' => 'Synthetic A']);
        $this->b = User::factory()->create(['role' => UserRole::MASTER, 'name' => 'Synthetic B']);
        $this->actingAs($this->admin);
        $this->client = Client::query()->create(['full_name' => 'Synthetic Client', 'phone' => '+421000002001', 'status' => 'ACTIVE']);
        $laserDevice = Device::query()->create(['name' => 'Synthetic Laser', 'cost' => 0]);
        $endoDevice = Device::query()->create(['name' => 'Synthetic Endosphere', 'cost' => 0]);
        $this->laser = $this->service('laser-epilation', $laserDevice);
        $this->brows = $this->service('brow-tint-shaping');
        $this->endosphere = $this->service('endosphere', $endoDevice);
    }

    private function service(string $code, ?Device $device = null): Service
    {
        return Service::query()->create([
            'name' => $code, 'code' => $code, 'duration_minutes' => 60,
            'base_price' => 25, 'is_active' => true, 'required_device_id' => $device?->id,
        ]);
    }

    private function settings(User $user, array $overrides = []): array
    {
        $fresh = $user->fresh();

        return [
            'is_bookable' => $fresh->is_bookable,
            'all_services' => $fresh->all_services,
            'service_ids' => $fresh->qualifiedServiceIds(),
            'booking_version' => $fresh->booking_version,
            ...$overrides,
        ];
    }

    private function configure(User $user, array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->patchJson('/api/admin/users/'.$user->id.'/booking', $this->settings($user, $overrides));
    }

    private function visit(Service $service, ?User $master, string $time, array $overrides = []): array
    {
        return [
            'client_id' => $this->client->id, 'service_id' => $service->id, 'master_id' => $master?->id,
            'zone' => 'Synthetic zone', 'starts_at' => $time, 'price' => 25, 'payment_method' => 'CASH',
            'visit_status' => 'SCHEDULED', ...$overrides,
        ];
    }

    public function test_defaults_opt_in_admin_and_role_boundary_with_optimistic_version(): void
    {
        $this->assertFalse($this->admin->is_bookable);
        $this->assertTrue($this->a->is_bookable);
        $this->assertTrue($this->a->all_services);
        foreach (['MASTER' => true, 'ADMIN' => false] as $role => $bookable) {
            $this->postJson('/api/admin/users', [
                'name' => 'New '.$role, 'email' => strtolower($role).'-new@example.test',
                'password' => 'SyntheticPassword123', 'role' => $role,
                // Account creation must not accept overposted booking flags; roles set defaults.
                'is_bookable' => ! $bookable, 'all_services' => false,
                'qualified_service_ids' => [$this->laser->id],
            ])->assertCreated()
                ->assertJsonPath('data.is_bookable', $bookable)
                ->assertJsonPath('data.all_services', true)
                ->assertJsonPath('data.service_ids', []);
        }

        $old = $this->settings($this->admin);
        $this->postJson('/api/admin/visits', $this->visit($this->laser, $this->admin, '2027-01-15T10:00:00+01:00'))
            ->assertUnprocessable()->assertJsonValidationErrors('master_id');

        $this->configure($this->admin, ['is_bookable' => true, 'all_services' => false, 'service_ids' => [$this->brows->id]])
            ->assertOk()->assertJsonPath('data.role', 'ADMIN')->assertJsonPath('data.booking_version', 2);
        $this->patchJson('/api/admin/users/'.$this->admin->id.'/booking', $old)->assertConflict()
            ->assertJsonPath('data.is_bookable', true)->assertJsonPath('data.service_ids', [$this->brows->id]);

        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->admin, '2027-01-15T10:00:00+01:00'))->assertOk();
        $this->postJson('/api/admin/calendar/quick-visit', $this->visit($this->laser, $this->admin, '2027-01-15T12:00:00+01:00'))
            ->assertUnprocessable()->assertJsonValidationErrors('master_id');

        $this->actingAs($this->a);
        $this->configure($this->a, ['is_bookable' => false])->assertForbidden();
        $this->configure($this->admin, ['all_services' => true, 'service_ids' => []])->assertForbidden();
        $this->getJson('/api/admin/users')->assertForbidden();
        $this->assertTrue($this->a->fresh()->is_bookable);
        $this->assertFalse($this->admin->fresh()->all_services);
    }

    public function test_shared_laser_and_master_conflicts_coexist_with_qualification_rules(): void
    {
        $this->configure($this->a, ['all_services' => false, 'service_ids' => [$this->laser->id]])
            ->assertOk();
        $this->configure($this->b, ['all_services' => false, 'service_ids' => [$this->laser->id, $this->brows->id, $this->endosphere->id]])
            ->assertOk();

        $at = '2027-01-15T10:00:00+01:00';
        $this->postJson('/api/admin/visits', $this->visit($this->brows, $this->a, $at))
            ->assertUnprocessable()->assertJsonValidationErrors('master_id');
        $this->postJson('/api/admin/visits', $this->visit($this->laser, $this->a, $at))->assertOk();
        $this->postJson('/api/admin/calendar/quick-visit', $this->visit($this->laser, $this->b, $at))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/admin/visits', $this->visit($this->laser, null, $at))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/admin/calendar/quick-visit', $this->visit($this->brows, $this->b, $at))->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->endosphere, $this->b, $at))
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $this->postJson('/api/admin/visits', $this->visit($this->laser, $this->a, '2027-01-15T11:00:00+01:00'))->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->endosphere, $this->b, '2027-01-15T11:00:00+01:00'))->assertOk();
        $this->assertDatabaseCount('visits', 4);
    }

    public function test_disabled_or_unqualified_master_cannot_be_rebooked_but_history_is_editable(): void
    {
        $at = '2027-01-15T10:00:00+01:00';
        $original = $this->visit($this->laser, $this->a, $at);
        $id = $this->postJson('/api/admin/visits', $original)->assertOk()->json('data.id');
        $originalDevice = Visit::query()->findOrFail($id)->device_id;

        $this->configure($this->a, ['is_bookable' => false])->assertOk();
        $meta = $this->getJson('/api/admin/meta')->assertOk()->json();
        $this->assertNotContains($this->a->id, array_column($meta['masters'], 'id'));
        $this->assertContains($this->a->id, array_column($meta['calendar_masters'], 'id'));
        $this->putJson('/api/admin/visits/'.$id, [...$original, 'master_comment' => 'Legacy note', 'price' => 19])
            ->assertOk()->assertJsonPath('data.master_id', $this->a->id)->assertJsonPath('data.price', 19)
            ->assertJsonPath('data.device_id', $originalDevice)->assertJsonPath('data.duration_minutes', 60);
        $this->putJson('/api/admin/visits/'.$id, [...$original, 'starts_at' => '2027-01-15T12:00:00+01:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('master_id');
        $this->putJson('/api/admin/visits/'.$id, [...$original, 'visit_status' => 'CANCELED'])->assertOk();
        $this->putJson('/api/admin/visits/'.$id, $original)->assertUnprocessable()->assertJsonValidationErrors('master_id');

        // Even removing the master cannot defeat the shared laser lock on reactivation.
        $this->postJson('/api/admin/visits', $this->visit($this->laser, $this->b, $at))->assertOk();
        $this->putJson('/api/admin/visits/'.$id, [...$original, 'master_id' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('starts_at');

        $this->configure($this->a, ['is_bookable' => true, 'all_services' => false, 'service_ids' => [$this->brows->id]])->assertOk();
        $this->putJson('/api/admin/visits/'.$id, [...$original, 'starts_at' => '2027-01-15T12:00:00+01:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('master_id');
        $this->putJson('/api/admin/visits/'.$id, [...$original, 'master_id' => $this->b->id, 'starts_at' => '2027-01-15T12:00:00+01:00'])
            ->assertOk()->assertJsonPath('data.master_id', $this->b->id);
    }

    public function test_legacy_admin_visit_can_be_edited_and_cancelled_without_enabling_admin_as_master(): void
    {
        $at = '2027-01-15T10:00:00+01:00';
        $original = $this->visit($this->laser, $this->admin, $at);
        // Existing data created before the explicit booking-eligibility migration.
        $legacy = Visit::query()->create([...$original, 'duration_minutes' => 60, 'device_id' => $this->laser->required_device_id, 'starts_at' => '2027-01-15 09:00:00']);
        $this->putJson('/api/admin/visits/'.$legacy->id, [...$original, 'device_id' => $legacy->device_id, 'price' => 18, 'master_comment' => 'Old note'])
            ->assertOk()->assertJsonPath('data.master_id', $this->admin->id)->assertJsonPath('data.price', 18);
        $this->putJson('/api/admin/visits/'.$legacy->id, [...$original, 'starts_at' => '2027-01-15T12:00:00+01:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('master_id');
        $this->putJson('/api/admin/visits/'.$legacy->id, [...$original, 'visit_status' => 'CANCELED'])->assertOk();
        $this->assertFalse($this->admin->fresh()->is_bookable);
    }

    public function test_reassignment_and_inquiry_use_the_same_validation_without_consuming_the_inquiry(): void
    {
        $this->configure($this->b, ['all_services' => false, 'service_ids' => [$this->brows->id]])->assertOk();
        $inquiry = new SiteInquiry;
        $inquiry->forceFill([
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64),
            'service_id' => 'laser-epilation', 'service_name' => 'Synthetic laser',
            'price_id' => 'synthetic-price', 'price_label' => 'Synthetic item', 'price_cents' => 2500,
            'name' => 'Synthetic inquiry', 'phone' => '+421000002001',
        ])->save();
        $at = '2027-01-15T10:00:00+01:00';
        $url = '/api/admin/site-inquiries/'.$inquiry->id.'/visit';
        $this->postJson($url, $this->visit($this->laser, $this->b, $at))->assertUnprocessable()->assertJsonValidationErrors('master_id');
        $this->assertDatabaseHas('site_inquiries', ['id' => $inquiry->id, 'status' => 'NEW', 'visit_id' => null]);
        $this->assertDatabaseCount('visits', 0);
        $id = $this->postJson($url, $this->visit($this->laser, $this->a, $at))->assertOk()->json('data.id');
        $this->putJson('/api/admin/visits/'.$id, $this->visit($this->laser, $this->b, $at))
            ->assertUnprocessable()->assertJsonValidationErrors('master_id');
        $this->assertDatabaseHas('visits', ['id' => $id, 'master_id' => $this->a->id]);
    }

    public function test_inactive_services_cannot_be_new_qualifications_and_legacy_selection_is_not_lost(): void
    {
        $this->configure($this->a, ['all_services' => false, 'service_ids' => [$this->laser->id, $this->brows->id]])->assertOk();
        $this->laser->update(['is_active' => false]);
        $this->configure($this->b, ['all_services' => false, 'service_ids' => [$this->laser->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('service_ids');
        $this->configure($this->a, ['is_bookable' => true])->assertOk()->assertJsonPath('data.service_ids', [$this->laser->id, $this->brows->id]);
        $this->configure($this->a, ['service_ids' => [$this->laser->id]])->assertUnprocessable()->assertJsonValidationErrors('service_ids');
        $this->configure($this->a, ['is_bookable' => false, 'service_ids' => [$this->laser->id]])->assertOk();
        $this->assertNotContains($this->laser->id, array_column($this->getJson('/api/admin/meta')->assertOk()->json('services'), 'id'));
        $this->configure($this->b, ['all_services' => false, 'service_ids' => []])->assertUnprocessable()->assertJsonValidationErrors('service_ids');
    }
}
