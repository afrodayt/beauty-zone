<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Service;
use App\Models\SiteInquiry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminClientAcquisitionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Client $a;

    private Client $b;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->actingAs($this->admin);
        $this->a = Client::query()->create(['full_name' => 'Synthetic A', 'phone' => '+421000002041', 'status' => 'ACTIVE']);
        $this->b = Client::query()->create(['full_name' => 'Synthetic B', 'phone' => '+421000002042', 'status' => 'NEW']);
        $this->service = Service::query()->create(['name' => 'Synthetic', 'code' => 'synthetic', 'duration_minutes' => 60, 'base_price' => 25, 'is_active' => true]);
    }

    private function profile(Client $client, array $overrides = []): array
    {
        $current = $this->getJson('/api/admin/clients/'.$client->id)->assertOk()->json('client');

        return [
            'full_name' => $current['full_name'], 'phone' => $current['phone'],
            'birth_date' => $current['birth_date'], 'status' => $current['status'], 'notes' => $current['notes'],
            'revision' => $current['revision'], ...$overrides,
        ];
    }

    private function visit(Client $client, string $startsAt, string $status): array
    {
        return ['client_id' => $client->id, 'service_id' => $this->service->id,
            'zone' => 'Synthetic', 'starts_at' => $startsAt, 'price' => 25, 'payment_method' => 'CASH',
            'visit_status' => $status];
    }

    private function inquiry(string $phone): SiteInquiry
    {
        return SiteInquiry::query()->create([
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64),
            'service_id' => 'synthetic', 'service_name' => 'Synthetic service', 'name' => 'Synthetic request', 'phone' => $phone,
        ]);
    }

    public function test_unknown_is_default_manual_choices_and_filters_are_explicit(): void
    {
        $url = '/api/admin/clients/'.$this->a->id;
        $this->getJson($url)->assertOk()->assertJsonPath('client.cohort', null)->assertJsonPath('client.acquisition_source', null);
        $this->putJson($url, $this->profile($this->a, ['cohort' => 'bogus']))->assertUnprocessable()->assertJsonValidationErrors('cohort');
        $this->putJson($url, $this->profile($this->a, ['cohort' => 'legacy_partner', 'acquisition_source' => 'instagram']))
            ->assertOk()->assertJsonPath('data.cohort', 'legacy_partner')->assertJsonPath('data.acquisition_source', 'instagram');
        $created = $this->postJson('/api/admin/clients', ['full_name' => 'Synthetic C', 'phone' => '+421000002043', 'status' => 'NEW',
            'cohort' => 'new_salon', 'acquisition_source' => 'website'])->assertCreated()->json('data.id');
        $this->getJson('/api/admin/clients?cohort=legacy_partner&acquisition_source=instagram')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->a->id);
        $this->getJson('/api/admin/clients?cohort=new_salon&acquisition_source=website')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $created);
        $this->getJson('/api/admin/clients?cohort=unknown&acquisition_source=unknown')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->b->id);
        $this->getJson('/api/admin/clients?acquisition_source=invalid')->assertUnprocessable()->assertJsonValidationErrors('acquisition_source');
        $this->putJson($url, $this->profile($this->a, ['cohort' => null, 'acquisition_source' => null]))->assertOk()
            ->assertJsonPath('data.cohort', null)->assertJsonPath('data.acquisition_source', null);
    }

    public function test_master_cannot_read_write_filter_or_clear_classifications_but_may_edit_contacts(): void
    {
        $url = '/api/admin/clients/'.$this->a->id;
        $this->a->update(['cohort' => 'new_salon', 'acquisition_source' => 'referral']);
        $master = User::factory()->create(['role' => UserRole::MASTER]);
        $this->actingAs($master);
        $this->getJson($url)->assertOk()->assertJsonMissingPath('client.cohort')->assertJsonMissingPath('client.acquisition_source')
            ->assertJsonMissingPath('linked_inquiries')->assertJsonMissingPath('inquiries_meta');
        $this->getJson('/api/admin/clients')->assertOk()->assertJsonMissingPath('data.0.cohort')->assertJsonMissingPath('data.0.acquisition_source');
        $this->getJson('/api/admin/clients?cohort=unknown')->assertForbidden();
        $this->getJson('/api/admin/clients?acquisition_source=website')->assertForbidden();
        $this->putJson($url, $this->profile($this->a, ['cohort' => null]))->assertForbidden();
        $this->putJson($url, $this->profile($this->a, ['acquisition_source' => 'phone']))->assertForbidden();
        $this->postJson('/api/admin/clients', ['full_name' => 'Synthetic', 'phone' => '12345678', 'status' => 'NEW', 'cohort' => 'new_salon'])
            ->assertForbidden();
        $this->putJson($url, $this->profile($this->a, ['full_name' => 'Edited by master']))->assertOk()->assertJsonMissingPath('data.cohort');
        $this->assertDatabaseHas('clients', ['id' => $this->a->id, 'cohort' => 'new_salon', 'acquisition_source' => 'referral', 'full_name' => 'Edited by master']);
    }

    public function test_classification_participates_in_revision_and_missing_fields_preserve_it(): void
    {
        $url = '/api/admin/clients/'.$this->a->id;
        $old = $this->profile($this->a);
        $this->putJson($url, [...$old, 'cohort' => 'legacy_partner', 'acquisition_source' => 'google_maps'])->assertOk();
        $this->putJson($url, [...$old, 'full_name' => 'Stale'])->assertConflict()->assertJsonPath('data.cohort', 'legacy_partner');
        $this->putJson($url, $this->profile($this->a, ['notes' => 'Edited after refresh']))->assertOk()->assertJsonPath('data.acquisition_source', 'google_maps');
        $this->assertDatabaseHas('clients', ['id' => $this->a->id, 'full_name' => 'Synthetic A', 'cohort' => 'legacy_partner', 'acquisition_source' => 'google_maps']);
    }

    public function test_actual_arrivals_and_linked_returning_request_do_not_reclassify_client(): void
    {
        $url = '/api/admin/clients/'.$this->a->id;
        $this->a->update(['cohort' => 'legacy_partner', 'acquisition_source' => 'referral']);
        $this->postJson('/api/admin/visits', $this->visit($this->a, '2020-01-03T10:00:00Z', 'ARRIVED'))->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->a, '2020-01-01T10:00:00Z', 'ARRIVED'))->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->a, '2020-01-02T10:00:00Z', 'CANCELED'))->assertOk();
        $this->postJson('/api/admin/visits', $this->visit($this->a, '2020-01-04T10:00:00Z', 'NO_SHOW'))->assertOk();
        $unlinked = $this->inquiry($this->a->phone);
        $inquiry = $this->inquiry($this->b->phone); // link by selected client, not phone
        $booking = [...$this->visit($this->a, '2020-01-05T10:00:00Z', 'ARRIVED'), 'master_id' => User::factory()->create(['role' => UserRole::MASTER])->id];
        $visitId = $this->postJson('/api/admin/site-inquiries/'.$inquiry->id.'/visit', $booking)->assertOk()->json('data.id');
        $this->getJson($url)->assertOk()
            ->assertJsonPath('client.first_visit_at', '2020-01-01T10:00:00+00:00')
            ->assertJsonPath('client.last_visit_at', '2020-01-05T10:00:00+00:00')
            ->assertJsonPath('client.arrived_visits_count', 3)
            ->assertJsonPath('client.cohort', 'legacy_partner')->assertJsonPath('client.acquisition_source', 'referral')
            ->assertJsonCount(1, 'linked_inquiries')->assertJsonPath('linked_inquiries.0.id', $inquiry->id)
            ->assertJsonPath('linked_inquiries.0.visit_id', $visitId);
        $this->getJson('/api/admin/clients/'.$this->b->id)->assertOk()->assertJsonCount(0, 'linked_inquiries');
        $this->putJson('/api/admin/visits/'.$visitId, [...$booking, 'client_id' => $this->b->id])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'linked_inquiries')->assertJsonPath('client.arrived_visits_count', 2);
        $this->getJson('/api/admin/clients/'.$this->b->id)->assertOk()->assertJsonCount(1, 'linked_inquiries')
            ->assertJsonPath('client.acquisition_source', null)->assertJsonPath('client.arrived_visits_count', 1);
        $this->deleteJson('/api/admin/visits/'.$visitId)->assertOk();
        $this->deleteJson('/api/admin/clients/'.$this->b->id)->assertOk();
        $this->getJson('/api/admin/clients/'.$this->b->id)->assertOk()->assertJsonPath('client.is_archived', true)
            ->assertJsonPath('client.arrived_visits_count', 0)->assertJsonPath('client.first_visit_at', null)
            ->assertJsonCount(1, 'linked_inquiries')->assertJsonPath('linked_inquiries.0.visit_deleted', true);
        $this->assertDatabaseHas('site_inquiries', ['id' => $unlinked->id, 'visit_id' => null]);
    }
}
