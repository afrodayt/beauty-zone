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

class AdminOperationalServicesTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/services';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN]));
    }

    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Synthetic laser',
            'code' => 'laser-epilation',
            'color' => '#ca9966',
            'duration_minutes' => 60,
            'base_price' => 22.50,
            'is_active' => true,
            ...$overrides,
        ];
    }

    private function savePayload(int $id, array $overrides = []): array
    {
        return $this->payload([
            'revision' => $this->getJson(self::URL.'/'.$id)->assertOk()->json('data.revision'),
            ...$overrides,
        ]);
    }

    public function test_admin_catalog_creation_edit_link_and_stable_code(): void
    {
        $this->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('meta.public_services.0.id', 'laser-epilation')
            ->assertJsonPath('meta.max_duration_minutes', Service::MAX_DURATION_MINUTES)
            ->assertJsonCount(0, 'data');

        $id = $this->postJson(self::URL, $this->payload())
            ->assertCreated()->assertJsonPath('data.code', 'laser-epilation')->json('data.id');
        $this->postJson(self::URL, $this->payload())->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson(self::URL, $this->payload(['code' => 'INVALID CODE']))
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->patchJson(self::URL.'/'.$id, $this->savePayload($id, ['code' => 'changed']))
            ->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->patchJson(self::URL.'/'.$id, $this->savePayload($id, ['name' => 'Edited laser', 'duration_minutes' => 90]))
            ->assertOk()->assertJsonPath('data.name', 'Edited laser')->assertJsonPath('data.duration_minutes', 90);

        $this->postJson(self::URL, $this->payload(['code' => 'internal-only', 'duration_minutes' => 5, 'base_price' => 0]))
            ->assertCreated()->assertJsonPath('data.code', 'internal-only');
        $this->postJson(self::URL, $this->payload(['code' => 'bad-duration', 'duration_minutes' => 601, 'base_price' => -1]))
            ->assertUnprocessable()->assertJsonValidationErrors(['duration_minutes', 'base_price']);

        $inquiry = new SiteInquiry;
        $inquiry->forceFill([
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('a', 64),
            'service_id' => 'laser-epilation',
            'service_name' => 'Laserova epilacia',
            'price_id' => 'test-price',
            'price_label' => 'Test item',
            'price_cents' => 1500,
            'name' => 'Synthetic client',
            'phone' => '+421000000001',
        ])->save();
        $this->getJson('/api/admin/site-inquiries/'.$inquiry->id)
            ->assertOk()->assertJsonPath('draft.service_id', $id)->assertJsonPath('draft.price', 15);

        $this->patchJson(self::URL.'/'.$id, $this->savePayload($id, ['is_active' => false]))->assertOk();
        $this->getJson('/api/admin/site-inquiries/'.$inquiry->id)->assertOk()->assertJsonPath('draft.service_id', null);
        $this->getJson(self::URL.'?active=0')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/meta')->assertOk()->assertJsonCount(1, 'services');
        $this->patchJson(self::URL.'/'.$id, $this->savePayload($id))->assertOk()->assertJsonPath('data.is_active', true);
    }

    public function test_concurrent_operational_edits_return_conflict_even_after_apparatus_assignment(): void
    {
        $created = $this->postJson(self::URL, $this->payload())->assertCreated()->json('data');
        $id = $created['id'];
        $original = $created['revision'];
        $device = Device::query()->create(['name' => 'Synthetic device', 'cost' => 0]);

        // No timestamp granularity dependency. Both edits happen without waiting for the clock.
        $this->patchJson(self::URL.'/'.$id, $this->payload(['duration_minutes' => 75]))
            ->assertUnprocessable()->assertJsonValidationErrors('revision');
        $latest = $this->patchJson(self::URL.'/'.$id, $this->payload([
            'revision' => $original, 'base_price' => 45, 'name' => 'Other administrator', 'is_active' => false,
        ]))->assertOk()->json('data');
        $this->assertNotSame($original, $latest['revision']);

        // The apparatus response shows the current record but the earlier form retains its original revision.
        $this->patchJson(self::URL.'/'.$id.'/required-device', ['required_device_id' => $device->id])
            ->assertOk()->assertJsonPath('data.revision', $latest['revision']);

        $staleForm = $this->payload(['revision' => $original, 'duration_minutes' => 75]);
        foreach (['PATCH', 'PUT'] as $method) {
            $this->json($method, self::URL.'/'.$id, $staleForm)
                ->assertConflict()
                ->assertJsonPath('data.revision', $latest['revision'])
                ->assertJsonPath('data.base_price', 45)
                ->assertJsonPath('data.name', 'Other administrator')
                ->assertJsonPath('data.is_active', false)
                ->assertJsonPath('data.duration_minutes', 60)
                ->assertJsonPath('data.required_device_id', $device->id);
        }

        // After explicitly opening the latest version, the requested duration can be applied without losing B's changes.
        $this->patchJson(self::URL.'/'.$id, [
            ...$latest, 'duration_minutes' => 75, 'required_device_id' => null,
        ])->assertOk()->assertJsonPath('data.duration_minutes', 75)
            ->assertJsonPath('data.base_price', 45)->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.required_device_id', $device->id);
    }

    public function test_legacy_retired_codes_are_visible_only_on_admin_request_and_restorable_without_recreating(): void
    {
        $created = $this->postJson(self::URL, $this->payload())->assertCreated()->json('data');
        $id = $created['id'];
        $device = Device::query()->create(['name' => 'Old apparatus', 'cost' => 0]);
        $service = Service::query()->findOrFail($id);
        $service->update(['required_device_id' => $device->id]);
        $client = Client::query()->create(['full_name' => 'Synthetic legacy client', 'phone' => '+421000000003', 'status' => 'ACTIVE']);
        $visitId = $this->postJson('/api/admin/visits', [
            'client_id' => $client->id, 'service_id' => $id,
            'zone' => 'Legacy zone', 'starts_at' => '2027-01-21T10:00:00+01:00',
            'price' => 17.50, 'payment_method' => 'CASH', 'visit_status' => 'SCHEDULED',
        ])->assertOk()->json('data.id');
        // Simulate pre-existing historical data, not a permitted API deletion.
        $service->delete();
        $device->delete();

        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::URL.'?include_retired=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_retired', true)->assertJsonPath('data.0.code', 'laser-epilation');
        $this->postJson(self::URL, $this->payload())->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->actingAs(User::factory()->create(['role' => UserRole::MASTER]));
        $this->getJson(self::URL.'?include_retired=1')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(self::URL.'/'.$id.'/restore')->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN]));
        $this->postJson(self::URL.'/'.$id.'/restore')->assertOk()->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.is_retired', false)->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.required_device_id', null)->assertJsonPath('meta.cleared_unavailable_device', true);
        $this->assertDatabaseCount('services', 1);
        $visit = Visit::query()->findOrFail($visitId);
        $this->assertSame($id, $visit->service_id);
        $this->assertSame($device->id, $visit->device_id);
        $this->assertSame(60, $visit->duration_minutes);
        $this->assertSame(17.50, (float) $visit->price);
        $this->getJson('/api/admin/meta')->assertOk()->assertJsonCount(0, 'services');
        $this->deleteJson(self::URL.'/'.$id)->assertConflict();
        $this->assertDatabaseHas('services', ['id' => $id, 'deleted_at' => null, 'is_active' => false]);
        $this->patchJson(self::URL.'/'.$id, $this->savePayload($id))->assertOk()->assertJsonPath('data.is_active', true);
        $this->postJson(self::URL.'/'.$id.'/restore')->assertOk()->assertJsonPath('data.is_active', true);
    }

    public function test_master_can_read_but_not_mutate_operational_services(): void
    {
        $id = $this->postJson(self::URL, $this->payload())->assertCreated()->json('data.id');
        $this->actingAs(User::factory()->create(['role' => UserRole::MASTER]));
        $this->getJson(self::URL)->assertOk();
        $this->getJson(self::URL.'/'.$id)->assertOk();
        $this->getJson('/api/admin/meta')->assertOk()->assertJsonPath('services.0.id', $id);
        $this->postJson(self::URL, $this->payload(['code' => 'internal']))->assertForbidden();
        $this->patchJson(self::URL.'/'.$id, $this->savePayload($id, ['name' => 'Changed']))->assertForbidden();
        $this->patchJson(self::URL.'/'.$id.'/required-device', ['required_device_id' => null])->assertForbidden();
        $this->deleteJson(self::URL.'/'.$id)->assertForbidden();
        $this->assertDatabaseHas('services', ['id' => $id, 'name' => 'Synthetic laser', 'deleted_at' => null]);
    }

    public function test_ordinary_edit_keeps_visit_price_duration_and_device_assignment(): void
    {
        $id = $this->postJson(self::URL, $this->payload())->assertCreated()->json('data.id');
        $device = Device::query()->create(['name' => 'Synthetic device', 'cost' => 0]);
        $this->patchJson(self::URL.'/'.$id.'/required-device', ['required_device_id' => $device->id])->assertOk();
        $client = Client::query()->create(['full_name' => 'Synthetic client', 'phone' => '+421000000002', 'status' => 'ACTIVE']);
        $visitData = [
            'client_id' => $client->id,
            'service_id' => $id,
            'zone' => 'Synthetic zone',
            'starts_at' => '2027-01-20T10:00:00+01:00',
            'price' => 19,
            'payment_method' => 'CASH',
            'visit_status' => 'SCHEDULED',
        ];
        $visitId = $this->postJson('/api/admin/visits', $visitData)->assertOk()->json('data.id');

        $this->patchJson(self::URL.'/'.$id, $this->savePayload($id, [
            'duration_minutes' => 90,
            'base_price' => 45,
            'required_device_id' => null,
            'is_active' => false,
        ]))->assertOk()->assertJsonPath('data.required_device_id', $device->id);

        $visit = Visit::query()->findOrFail($visitId);
        $this->assertSame(60, $visit->duration_minutes);
        $this->assertSame($device->id, $visit->device_id);
        $this->assertSame(19.0, (float) $visit->price);
        $this->putJson('/api/admin/visits/'.$visitId, [...$visitData, 'master_comment' => 'Historical edit'])
            ->assertOk()->assertJsonPath('data.duration_minutes', 60);
        $this->postJson('/api/admin/visits', [...$visitData, 'starts_at' => '2027-01-20T12:00:00+01:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('service_id');
        $this->postJson('/api/admin/calendar/quick-visit', [...$visitData, 'starts_at' => '2027-01-20T12:00:00+01:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('service_id');

        $this->patchJson(self::URL.'/'.$id, $this->savePayload($id, ['duration_minutes' => 90]))->assertOk();
        $this->postJson('/api/admin/visits', [...$visitData, 'starts_at' => '2027-01-20T12:00:00+01:00'])
            ->assertOk()->assertJsonPath('data.duration_minutes', 90);
    }
}
