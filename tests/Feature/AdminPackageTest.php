<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\PackageTemplate;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminPackageTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Service $laser;

    private Service $massage;

    private PackageTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-10 09:00:00');
        $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN]));
        $this->client = Client::query()->create(['full_name' => 'Анна Тест', 'phone' => '+421900000001']);
        $this->laser = Service::query()->create(['name' => 'Laser', 'code' => 'laser', 'duration_minutes' => 60, 'base_price' => 50]);
        $this->massage = Service::query()->create(['name' => 'Massage', 'code' => 'massage', 'duration_minutes' => 60, 'base_price' => 40]);
        $this->template = PackageTemplate::query()->create([
            'name' => 'Laser 5', 'service_id' => $this->laser->id, 'procedure_count' => 5, 'price' => 200, 'duration_days' => 90,
        ]);
    }

    public function test_packages_need_a_login_and_are_open_to_both_roles(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::MASTER]));
        $this->getJson('/api/admin/client-packages')->assertOk();
        $this->postJson('/api/admin/client-packages', $this->assignment())->assertSuccessful();

        auth()->logout();
        $this->getJson('/api/admin/client-packages')->assertUnauthorized();
        $this->postJson('/api/admin/client-packages', $this->assignment())->assertUnauthorized();
    }

    public function test_editing_and_switching_off_a_template_leaves_sold_packages_alone(): void
    {
        $id = $this->assign();
        $before = ClientPackage::query()->findOrFail($id)->getAttributes();

        $this->putTemplate(['name' => 'New', 'procedure_count' => 9, 'price' => 999, 'duration_days' => 1, 'is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false);

        $this->assertSame($before, ClientPackage::query()->findOrFail($id)->getAttributes());
        $this->visit($id)->assertOk();
        $this->postJson('/api/admin/client-packages', $this->assignment(['allow_duplicate' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('package_template_id');
    }

    public function test_the_service_of_a_sold_template_is_fixed(): void
    {
        $this->putTemplate(['service_id' => $this->massage->id])->assertOk();
        $this->putTemplate(['service_id' => $this->laser->id])->assertOk();
        $this->assign();
        $this->putTemplate(['service_id' => $this->massage->id])->assertUnprocessable()->assertJsonValidationErrors('service_id');
        $this->getJson('/api/admin/package-templates')->assertJsonPath('data.0.client_packages_count', 1);
    }

    public function test_an_outdated_template_form_is_refused(): void
    {
        $stale = $this->template->fresh()->revision();
        $this->putTemplate(['name' => 'First'])->assertOk();
        $this->putTemplate(['name' => 'Second', 'revision' => $stale])->assertConflict();
        $this->assertSame('First', $this->template->fresh()->name);
    }

    public function test_nothing_with_history_can_be_deleted(): void
    {
        $id = $this->assign();
        $this->visit($id)->assertOk();
        $this->deleteJson("/api/admin/client-packages/{$id}")->assertConflict();
        $this->deleteJson("/api/admin/package-templates/{$this->template->id}")->assertConflict();
        $this->assertNotSoftDeleted('client_packages', ['id' => $id]);
        $this->assertNotSoftDeleted('package_templates', ['id' => $this->template->id]);
        $this->assertDatabaseCount('package_redemptions', 1);
    }

    public function test_a_repeated_assignment_saves_one_package_and_no_payment(): void
    {
        $body = $this->assignment();
        $id = $this->postJson('/api/admin/client-packages', $body)->assertSuccessful()->json('data.id');
        $this->postJson('/api/admin/client-packages', $body)->assertSuccessful()->assertJsonPath('data.id', $id);
        $this->postJson('/api/admin/client-packages', [...$body, 'purchased_amount' => 1])->assertConflict();

        $this->assertDatabaseCount('client_packages', 1);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_a_second_equal_package_needs_a_confirmation(): void
    {
        $this->assign();
        $this->postJson('/api/admin/client-packages', $this->assignment())
            ->assertUnprocessable()->assertJsonValidationErrors('allow_duplicate');
        $this->postJson('/api/admin/client-packages', $this->assignment(['allow_duplicate' => true]))->assertSuccessful();
        $this->assertDatabaseCount('client_packages', 2);
    }

    public function test_an_assignment_is_validated(): void
    {
        foreach ([
            'remaining_procedures' => 6,
            'expires_at' => '2027-01-09T00:00:00Z',
            'client_id' => 999,
            'purchased_amount' => -1,
        ] as $field => $value) {
            $this->postJson('/api/admin/client-packages', $this->assignment([$field => $value]))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->client->delete();
        $this->postJson('/api/admin/client-packages', $this->assignment())->assertUnprocessable()->assertJsonValidationErrors('client_id');
        $this->assertDatabaseCount('client_packages', 0);
    }

    public function test_only_the_term_and_the_cancellation_of_a_sold_package_can_change(): void
    {
        $payment = Payment::query()->create(['client_id' => $this->client->id, 'amount' => 200, 'payment_method' => 'CASH', 'paid_at' => now()]);
        $id = $this->assign();
        $other = Client::query()->create(['full_name' => 'Other', 'phone' => '+421900000002']);

        foreach (['client_id' => $other->id, 'remaining_procedures' => 5, 'purchased_amount' => 1] as $field => $value) {
            $this->putPackage($id, [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->putPackage($id, ['status' => 'CANCELED', 'expires_at' => '2027-02-01T10:00:00Z'])
            ->assertOk()->assertJsonPath('data.current_status', 'CANCELED');
        $this->visit($id)->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $this->putPackage($id, ['status' => 'ACTIVE', 'expires_at' => null])->assertOk()->assertJsonPath('data.current_status', 'ACTIVE');
        $this->assertSame($payment->fresh()->getAttributes(), Payment::query()->sole()->getAttributes());
        $this->assertSame(5, ClientPackage::query()->findOrFail($id)->remaining_procedures);
    }

    public function test_an_edit_does_not_overwrite_a_deduction_made_meanwhile(): void
    {
        $id = $this->assign();
        $stale = ClientPackage::query()->findOrFail($id)->revision();
        $this->visit($id)->assertOk();
        $this->putPackage($id, ['status' => 'CANCELED', 'revision' => $stale])->assertConflict();
        $this->assertBalance($id, 4, 'ACTIVE');
    }

    public function test_reopening_a_used_up_package_does_not_make_it_active(): void
    {
        $id = $this->assign(['remaining_procedures' => 1]);
        $this->visit($id)->assertOk();
        $this->assertBalance($id, 0, 'EXHAUSTED');
        $this->putPackage($id, ['status' => 'CANCELED'])->assertOk();
        $this->putPackage($id, ['status' => 'ACTIVE'])->assertOk();
        $this->assertBalance($id, 0, 'EXHAUSTED');
    }

    public function test_a_package_pays_only_for_its_client_and_service(): void
    {
        $id = $this->assign();
        $this->visit($id, ['service_id' => $this->massage->id])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $other = Client::query()->create(['full_name' => 'Other', 'phone' => '+421900000002']);
        $this->visit($id, ['client_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $this->assertDatabaseCount('visits', 0);

        $free = $this->assign(['package_template_id' => null, 'name' => 'Any']);
        $this->visit($free, ['service_id' => $this->massage->id])->assertOk();
        $this->assertBalance($id, 5, 'ACTIVE');
        $this->assertBalance($free, 4, 'ACTIVE');
    }

    public function test_the_balance_follows_the_visit_through_its_life(): void
    {
        $id = $this->assign(['remaining_procedures' => 1]);
        $visit = $this->visit($id, ['visit_status' => 'SCHEDULED'])->assertOk()->json('data.id');
        $this->assertBalance($id, 0, 'EXHAUSTED');

        $this->putVisit($visit, $id, ['visit_status' => 'ARRIVED'])->assertOk();
        // Existing rule: the status alone returns nothing, the administrator unticks the deduction.
        $this->putVisit($visit, $id, ['visit_status' => 'CANCELED'])->assertOk();
        $this->assertBalance($id, 0, 'EXHAUSTED');
        $this->assertDatabaseCount('package_redemptions', 1);

        $this->putVisit($visit, null, ['visit_status' => 'CANCELED'])->assertOk();
        $this->putVisit($visit, null, ['visit_status' => 'CANCELED'])->assertOk();
        $this->assertBalance($id, 1, 'ACTIVE');
        $this->assertDatabaseCount('package_redemptions', 0);

        $again = $this->visit($id)->assertOk()->json('data.id');
        $this->deleteJson("/api/admin/visits/{$again}")->assertOk();
        $this->assertBalance($id, 1, 'ACTIVE');
    }

    public function test_a_visit_already_paid_by_a_package_stays_editable_when_the_package_ends(): void
    {
        $id = $this->assign(['expires_at' => '2027-02-01T00:00:00Z']);
        $visit = $this->visit($id)->assertOk()->json('data.id');
        $this->travelTo('2027-03-01 09:00:00');

        $this->putVisit($visit, $id, ['master_comment' => 'late note'])->assertOk()->assertJsonPath('data.master_comment', 'late note');
        $this->assertBalance($id, 4, 'ACTIVE');
        $this->visit($id, ['starts_at' => '2027-03-02T10:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');

        // Another service is a new use of the package, so it is checked again and nothing is saved.
        $this->putVisit($visit, $id, ['service_id' => $this->massage->id])->assertUnprocessable();
        $this->assertBalance($id, 4, 'ACTIVE');
        $this->assertDatabaseCount('package_redemptions', 1);
    }

    public function test_the_same_visit_sent_twice_takes_one_procedure(): void
    {
        $id = $this->assign();
        $this->visit($id)->assertOk();
        $this->visit($id)->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $this->assertDatabaseCount('visits', 1);
        $this->assertBalance($id, 4, 'ACTIVE');
    }

    public function test_a_procedure_returns_to_a_package_deleted_in_the_past(): void
    {
        $id = $this->assign();
        $visit = $this->visit($id)->assertOk()->json('data.id');
        ClientPackage::query()->findOrFail($id)->delete();
        $this->deleteJson("/api/admin/visits/{$visit}")->assertOk();
        $this->assertSame(5, ClientPackage::withTrashed()->findOrFail($id)->remaining_procedures);
    }

    public function test_the_list_filters_by_real_state_and_client(): void
    {
        $other = Client::query()->create(['full_name' => 'Борис', 'phone' => '+421900000777']);
        foreach ([
            ['ACTIVE', 'ACTIVE', 3, null],
            ['SOON', 'ACTIVE', 3, '2027-01-20'],
            ['LATE', 'ACTIVE', 3, '2027-01-09'],
            ['EXPIRED', 'EXPIRED', 3, null],
            ['EMPTY', 'ACTIVE', 0, null],
            ['CANCELED', 'CANCELED', 3, null],
        ] as [$name, $status, $remaining, $expires]) {
            ClientPackage::query()->create(['client_id' => $name === 'SOON' ? $other->id : $this->client->id, 'name' => $name,
                'total_procedures' => 3, 'remaining_procedures' => $remaining, 'expires_at' => $expires, 'status' => $status]);
        }
        $names = fn (array $query): array => collect($this->getJson('/api/admin/client-packages?'.http_build_query($query))
            ->assertOk()->json('data'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['ACTIVE', 'SOON'], $names(['state' => 'ACTIVE']));
        $this->assertSame(['SOON'], $names(['state' => 'EXPIRES_SOON']));
        $this->assertSame(['EXPIRED', 'LATE'], $names(['state' => 'EXPIRED']));
        $this->assertSame(['EMPTY'], $names(['state' => 'EXHAUSTED']));
        $this->assertSame(['CANCELED'], $names(['state' => 'CANCELED']));
        $this->assertSame(['SOON'], $names(['search' => '0777']));
        $this->assertSame(['SOON'], $names(['search' => 'Борис']));
        $this->assertSame([], $names(['search' => 'Борис', 'state' => 'CANCELED']));
        $this->assertSame(['LATE'], $names(['search' => 'LATE']));
        $this->getJson('/api/admin/client-packages?per_page=2&page=3')->assertJsonPath('meta.last_page', 3)->assertJsonCount(2, 'data');
        $this->getJson('/api/admin/client-packages?state=WRONG')->assertUnprocessable();
    }

    public function test_the_client_card_shows_the_history(): void
    {
        $id = $this->assign();
        $visit = $this->visit($id)->assertOk()->json('data.id');
        $this->getJson("/api/admin/clients/{$this->client->id}")->assertOk()
            ->assertJsonPath('packages.0.service.name', 'Laser')
            ->assertJsonPath('packages.0.redemptions.0.visit_id', $visit)
            ->assertJsonPath('packages.0.redemptions.0.service_name', 'Laser')
            ->assertJsonPath('packages.0.redemptions.0.visit_status', 'ARRIVED');
    }

    private function assignment(array $data = []): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'client_id' => $this->client->id,
            'package_template_id' => $this->template->id,
            'name' => 'Laser 5',
            'total_procedures' => 5,
            'remaining_procedures' => 5,
            'purchased_amount' => 200,
            'expires_at' => null,
            ...$data,
        ];
    }

    private function assign(array $data = []): int
    {
        return $this->postJson('/api/admin/client-packages', $this->assignment($data))->assertSuccessful()->json('data.id');
    }

    private function putTemplate(array $data)
    {
        $current = $this->template->fresh();

        return $this->putJson("/api/admin/package-templates/{$current->id}", [
            ...$current->only(['name', 'service_id', 'procedure_count', 'price', 'duration_days', 'description', 'is_active']),
            'revision' => $current->revision(),
            ...$data,
        ]);
    }

    private function putPackage(int $id, array $data)
    {
        $current = ClientPackage::query()->findOrFail($id);

        return $this->putJson("/api/admin/client-packages/{$id}", [
            'revision' => $current->revision(), 'expires_at' => $current->expires_at?->toIso8601String(), 'status' => 'ACTIVE', ...$data,
        ]);
    }

    private function visitBody(?int $packageId, array $data): array
    {
        return [
            'client_id' => $this->client->id,
            'service_id' => $this->laser->id,
            'client_package_id' => $packageId,
            'deduct_from_package' => $packageId !== null,
            'zone' => 'Ноги',
            'starts_at' => '2027-01-12T10:00:00Z',
            'price' => 50,
            'payment_method' => 'PACKAGE',
            'visit_status' => 'ARRIVED',
            ...$data,
        ];
    }

    private function visit(int $packageId, array $data = [])
    {
        return $this->postJson('/api/admin/visits', $this->visitBody($packageId, $data));
    }

    private function putVisit(int $id, ?int $packageId, array $data = [])
    {
        return $this->putJson("/api/admin/visits/{$id}", $this->visitBody($packageId, $data));
    }

    private function assertBalance(int $id, int $remaining, string $status): void
    {
        $package = ClientPackage::query()->findOrFail($id);
        $this->assertSame([$remaining, $status], [$package->remaining_procedures, $package->status->value]);
    }
}
