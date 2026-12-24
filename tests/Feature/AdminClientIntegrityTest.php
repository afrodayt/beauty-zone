<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminClientIntegrityTest extends TestCase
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
        $this->b = Client::query()->create(['full_name' => 'Synthetic B', 'phone' => '+421000002042', 'status' => 'ACTIVE']);
        $this->service = Service::query()->create([
            'name' => 'Synthetic service', 'code' => 'synthetic-service', 'duration_minutes' => 60,
            'base_price' => 25, 'is_active' => true,
        ]);
    }

    private function profile(Client $client, array $overrides = []): array
    {
        $current = $this->getJson('/api/admin/clients/'.$client->id)->assertOk()->json('client');

        return [
            'full_name' => $current['full_name'], 'phone' => $current['phone'],
            'birth_date' => $current['birth_date'], 'status' => $current['status'], 'notes' => $current['notes'],
            'contra_pregnancy' => $current['contraindications']['pregnancy'],
            'contra_allergy' => $current['contraindications']['allergy'],
            'contra_skin_damage' => $current['contraindications']['skin_damage'],
            'contra_varicose' => $current['contraindications']['varicose'],
            'revision' => $current['revision'], ...$overrides,
        ];
    }

    private function visit(Client $client, string $startsAt, string $status = 'ARRIVED', array $overrides = []): array
    {
        return [
            'client_id' => $client->id, 'service_id' => $this->service->id, 'zone' => 'Synthetic',
            'starts_at' => $startsAt, 'price' => 25, 'payment_method' => 'CASH',
            'visit_status' => $status, ...$overrides,
        ];
    }

    public function test_profile_revision_blocks_stale_edit_but_derived_summary_does_not_invalidate_it(): void
    {
        $original = $this->profile($this->a);
        $this->putJson('/api/admin/clients/'.$this->a->id, [...$original, 'revision' => null])->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->putJson('/api/admin/clients/'.$this->a->id, [...$original, 'phone' => '+421000009999', 'notes' => 'Second admin'])
            ->assertOk();
        $this->putJson('/api/admin/clients/'.$this->a->id, [...$original, 'full_name' => 'Stale'])
            ->assertConflict()->assertJsonPath('data.full_name', 'Synthetic A')->assertJsonPath('data.phone', '+421000009999')
            ->assertJsonPath('data.notes', 'Second admin');

        $latest = $this->profile($this->a);
        $this->postJson('/api/admin/visits', $this->visit($this->a, '2027-01-15T10:00:00Z'))->assertOk();
        $this->putJson('/api/admin/clients/'.$this->a->id, [...$latest, 'full_name' => 'Synthetic A Edited'])->assertOk()
            ->assertJsonPath('data.last_visit_at', '2027-01-15T10:00:00+00:00');

        $this->assertDatabaseHas('clients', ['id' => $this->a->id, 'full_name' => 'Synthetic A Edited', 'phone' => '+421000009999']);
        $this->assertDatabaseHas('clients', ['id' => $this->b->id, 'full_name' => 'Synthetic B', 'phone' => '+421000002042']);
    }

    public function test_last_visit_is_max_arrived_for_backdates_cancellations_reassignment_and_deletion(): void
    {
        $recent = $this->visit($this->a, '2027-01-20T10:00:00Z');
        $older = $this->visit($this->a, '2027-01-10T10:00:00Z');
        $recentId = $this->postJson('/api/admin/visits', $recent)->assertOk()->json('data.id');
        $olderId = $this->postJson('/api/admin/visits', $older)->assertOk()->json('data.id');
        $this->assertSame('2027-01-20 10:00:00', $this->a->fresh()->last_visit_at->format('Y-m-d H:i:s'));

        $this->putJson('/api/admin/visits/'.$recentId, [...$recent, 'client_id' => $this->b->id])->assertOk();
        $this->assertSame('2027-01-10 10:00:00', $this->a->fresh()->last_visit_at->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-20 10:00:00', $this->b->fresh()->last_visit_at->format('Y-m-d H:i:s'));

        $this->putJson('/api/admin/visits/'.$olderId, [...$older, 'visit_status' => 'CANCELED'])->assertOk();
        $this->assertNull($this->a->fresh()->last_visit_at);
        $this->deleteJson('/api/admin/visits/'.$recentId)->assertOk();
        $this->assertNull($this->b->fresh()->last_visit_at);

        $this->putJson('/api/admin/visits/'.$olderId, $older)->assertOk();
        $this->assertSame('2027-01-10 10:00:00', $this->a->fresh()->last_visit_at->format('Y-m-d H:i:s'));

        // Pre-existing erroneous cached summaries must never be shown in the card/list.
        $this->a->update(['last_visit_at' => '2025-01-01 00:00:00']);
        $this->getJson('/api/admin/clients/'.$this->a->id)->assertOk()->assertJsonPath('client.last_visit_at', '2027-01-10T10:00:00+00:00');
        $this->getJson('/api/admin/clients?search=Synthetic%20A')->assertOk()->assertJsonPath('data.0.last_visit_at', '2027-01-10T10:00:00+00:00');
    }

    public function test_archive_blocks_live_visits_keeps_history_and_prevents_new_booking_until_restored(): void
    {
        $this->travelTo(now('UTC')->setDate(2027, 1, 15)->setTime(10, 0));
        $ongoing = $this->visit($this->a, '2027-01-15T09:30:00Z', 'SCHEDULED');
        $future = $this->visit($this->a, '2027-01-15T12:00:00Z', 'SCHEDULED');
        $past = $this->visit($this->a, '2027-01-10T10:00:00Z');
        $pastId = $this->postJson('/api/admin/visits', $past)->assertOk()->json('data.id');
        $ongoingId = $this->postJson('/api/admin/visits', $ongoing)->assertOk()->json('data.id');
        $futureId = $this->postJson('/api/admin/visits', $future)->assertOk()->json('data.id');
        $url = '/api/admin/clients/'.$this->a->id;
        $this->deleteJson($url)->assertConflict();
        $this->putJson('/api/admin/visits/'.$futureId, [...$future, 'visit_status' => 'CANCELED'])->assertOk();
        $this->deleteJson($url)->assertConflict();
        $this->putJson('/api/admin/visits/'.$ongoingId, [...$ongoing, 'visit_status' => 'CANCELED'])->assertOk();

        Payment::query()->create(['client_id' => $this->a->id, 'visit_id' => $pastId, 'amount' => 25, 'payment_method' => 'CASH', 'paid_at' => '2027-01-10 11:00:00']);
        $this->deleteJson($url)->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('client.is_archived', true)
            ->assertJsonCount(3, 'visits')->assertJsonCount(1, 'payments');
        $this->getJson('/api/admin/clients?archive=1')->assertOk()->assertJsonPath('data.0.id', $this->a->id);
        $this->getJson('/api/admin/meta')->assertOk()->assertJsonMissingExact(['id' => $this->a->id, 'full_name' => 'Synthetic A', 'phone' => '+421000002041']);
        $this->getJson('/api/admin/visits/'.$pastId)->assertOk()->assertJsonPath('data.client.full_name', 'Synthetic A')->assertJsonPath('data.client.is_archived', true);
        $this->getJson('/api/admin/calendar?view=day&date=2027-01-10')->assertOk()->assertJsonPath('events.0.title', 'Synthetic A - Synthetic service');
        $this->getJson('/api/admin/payments')->assertOk()->assertJsonPath('data.0.client.full_name', 'Synthetic A');

        $this->postJson('/api/admin/visits', $future)->assertUnprocessable()->assertJsonValidationErrors('client_id');
        $this->postJson('/api/admin/calendar/quick-visit', $future)->assertUnprocessable()->assertJsonValidationErrors('client_id');
        $this->putJson('/api/admin/visits/'.$ongoingId, $ongoing)->assertUnprocessable()->assertJsonValidationErrors('client_id');
        $this->putJson('/api/admin/visits/'.$pastId, [...$past, 'master_comment' => 'Historical note', 'price' => 24])
            ->assertOk()->assertJsonPath('data.client.full_name', 'Synthetic A');
        $this->putJson('/api/admin/visits/'.$pastId, [...$past, 'starts_at' => '2027-01-17T10:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors('client_id');

        $otherVisit = $this->postJson('/api/admin/visits', $this->visit($this->b, '2027-01-15T12:00:00Z', 'SCHEDULED'))->assertOk()->json('data.id');
        $this->putJson('/api/admin/visits/'.$otherVisit, $future)->assertUnprocessable()->assertJsonValidationErrors('client_id');

        $this->postJson($url.'/restore')->assertOk()->assertJsonPath('data.is_archived', false);
        $this->postJson('/api/admin/visits', $future)->assertOk();
        $this->travelBack();
    }

    public function test_master_can_work_with_contacts_but_cannot_archive_or_restore(): void
    {
        $master = User::factory()->create(['role' => UserRole::MASTER]);
        $this->actingAs($master);
        $url = '/api/admin/clients/'.$this->a->id;
        $this->getJson($url)->assertOk();
        $this->putJson($url, $this->profile($this->a, ['notes' => 'Master note']))->assertOk();
        $this->deleteJson($url)->assertForbidden();
        $this->getJson('/api/admin/clients?archive=1')->assertForbidden();
        $this->actingAs($this->admin);
        $pastId = $this->postJson('/api/admin/visits', $this->visit($this->a, '2020-01-15T10:00:00Z', 'ARRIVED'))->assertOk()->json('data.id');
        $oldDraft = $this->profile($this->a);
        $this->deleteJson($url)->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('client.is_archived', true);
        $this->actingAs($master);
        $this->getJson('/api/admin/visits/'.$pastId)->assertOk()
            ->assertJsonStructure(['data' => ['client' => ['id', 'full_name', 'phone', 'is_archived']]])
            ->assertJsonMissingPath('data.client.notes')->assertJsonMissingPath('data.client.birth_date')->assertJsonMissingPath('data.client.contraindications');
        $this->getJson($url)->assertNotFound();
        $this->postJson($url.'/restore')->assertForbidden();
        $this->putJson($url, $oldDraft)->assertNotFound();
    }

    public function test_client_cannot_be_reassigned_after_linked_payment_even_if_payment_was_archived(): void
    {
        $visit = $this->visit($this->a, '2020-01-15T10:00:00Z', 'ARRIVED');
        $id = $this->postJson('/api/admin/visits', $visit)->assertOk()->json('data.id');
        $payment = Payment::query()->create(['client_id' => $this->a->id, 'visit_id' => $id,
            'amount' => 10, 'payment_method' => 'CASH', 'paid_at' => '2020-01-15 10:00:00']);
        $moved = [...$visit, 'client_id' => $this->b->id];
        $this->putJson('/api/admin/visits/'.$id, $moved)->assertUnprocessable()->assertJsonValidationErrors('client_id');
        $this->putJson('/api/admin/visits/'.$id, [...$visit, 'master_comment' => 'Historical notes'])->assertOk();
        $payment->delete();
        $this->putJson('/api/admin/visits/'.$id, $moved)->assertUnprocessable()->assertJsonValidationErrors('client_id');
        $this->assertDatabaseHas('visits', ['id' => $id, 'client_id' => $this->a->id]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'client_id' => $this->a->id, 'visit_id' => $id]);
    }

    public function test_update_phone_matches_are_read_after_write_transaction(): void
    {
        $baseLevel = \Illuminate\Support\Facades\DB::transactionLevel();
        $phones = new class extends \App\Services\Admin\ClientPhone
        {
            public array $transactionLevels = [];

            public function matches(string $phone, ?int $excludeId = null): array
            {
                $this->transactionLevels[] = \Illuminate\Support\Facades\DB::transactionLevel();

                return parent::matches($phone, $excludeId);
            }
        };
        $this->app->instance(\App\Services\Admin\ClientPhone::class, $phones);
        $url = '/api/admin/clients/'.$this->a->id;
        $this->putJson($url, $this->profile($this->a, ['phone' => $this->b->phone]))->assertOk()
            ->assertJsonPath('meta.phone_matches.total', 1);
        $this->assertSame([$baseLevel], $phones->transactionLevels);
    }

    public function test_history_has_independent_pages_and_client_list_clamps_page_size(): void
    {
        for ($i = 1; $i <= 35; $i++) {
            Visit::query()->create([...$this->visit($this->a, sprintf('2027-01-%02dT10:00:00Z', min($i, 28))), 'duration_minutes' => 60]);
            Payment::query()->create(['client_id' => $this->a->id, 'amount' => 1, 'payment_method' => 'CASH', 'paid_at' => '2027-01-01 10:00:00']);
        }
        $url = '/api/admin/clients/'.$this->a->id;
        $this->getJson($url)->assertOk()->assertJsonCount(30, 'visits')->assertJsonCount(30, 'payments')
            ->assertJsonPath('history_meta.visits.total', 35)->assertJsonPath('history_meta.payments.total', 35);
        $this->getJson($url.'?visits_page=2')->assertOk()->assertJsonCount(5, 'visits')->assertJsonCount(30, 'payments')
            ->assertJsonPath('history_meta.visits.current_page', 2);
        $this->getJson($url.'?payments_page=2')->assertOk()->assertJsonCount(30, 'visits')->assertJsonCount(5, 'payments')
            ->assertJsonPath('history_meta.payments.current_page', 2);
        $this->getJson('/api/admin/clients?per_page=0')->assertOk()->assertJsonPath('meta.per_page', 1);
        $this->getJson('/api/admin/clients?per_page=1000')->assertOk()->assertJsonPath('meta.per_page', 100);
    }

    public function test_shared_phone_is_a_warning_never_a_unique_constraint_or_identity_merge(): void
    {
        $first = $this->postJson('/api/admin/clients', ['full_name' => 'Synthetic family one', 'phone' => '+421 (0) 900 000 123', 'status' => 'ACTIVE'])
            ->assertCreated()->assertJsonPath('meta.phone_matches.total', 0)->json('data.id');
        $this->getJson('/api/admin/clients/phone-matches?phone=00421900000123')->assertOk()->assertJsonPath('total', 1);
        $second = $this->postJson('/api/admin/clients', ['full_name' => 'Synthetic family two', 'phone' => '00421 900-000-123', 'status' => 'ACTIVE'])
            ->assertCreated()->assertJsonPath('meta.phone_matches.total', 1)->json('data.id');
        $this->assertNotSame($first, $second);
        $this->getJson('/api/admin/clients/phone-matches?phone=00421900000123&exclude_id='.$second)->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/admin/clients/phone-matches?phone=0900000123')->assertOk()->assertJsonPath('total', 0);
        $this->deleteJson('/api/admin/clients/'.$first)->assertOk();
        $this->getJson('/api/admin/clients/phone-matches?phone=00421900000123')->assertOk()
            ->assertJsonPath('active', 1)->assertJsonPath('archived', 1);
    }
}
