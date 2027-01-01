<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\PackageOperation;
use App\Models\PackageTemplate;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Services\Admin\FinanceService;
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

    public function test_a_master_only_sees_usable_packages_of_a_visit_and_redeems_them(): void
    {
        $id = $this->assign();
        $payment = $this->pay($id)->assertSuccessful()->json('data.id');
        $canceled = $this->assign(['allow_duplicate' => true]);
        $this->putPackage($canceled, ['status' => 'CANCELED'])->assertOk();
        $revision = ClientPackage::query()->findOrFail($id)->revision();
        $this->actingAs(User::factory()->create(['role' => UserRole::MASTER, 'name' => 'Мастер']));

        $this->getJson('/api/admin/client-packages')->assertUnprocessable();
        $this->getJson("/api/admin/client-packages?client_id={$this->client->id}")->assertUnprocessable();
        $query = "client_id={$this->client->id}&service_id=";
        $this->getJson("/api/admin/client-packages?{$query}{$this->laser->id}&state=CANCELED")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/admin/client-packages?{$query}{$this->massage->id}")->assertOk()->assertJsonCount(0, 'data');
        $seen = $this->getJson("/api/admin/client-packages?{$query}{$this->laser->id}")->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame($id, $seen['id']);
        foreach (['purchased_amount', 'payment', 'payment_state', 'history', 'client'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $seen);
        }
        $card = $this->getJson("/api/admin/clients/{$this->client->id}")->assertOk()->assertJsonCount(1, 'packages')->json('packages.0');
        $this->assertArrayNotHasKey('history', $card);
        $this->getJson('/api/admin/meta')->assertJsonCount(0, 'active_packages')->assertJsonCount(0, 'package_templates');

        $this->getJson("/api/admin/client-packages/{$id}")->assertForbidden();
        $this->postJson('/api/admin/client-packages', $this->assignment())->assertForbidden();
        $this->putJson("/api/admin/client-packages/{$id}", ['revision' => $revision, 'expires_at' => null, 'status' => 'CANCELED'])->assertForbidden();
        $this->deleteJson("/api/admin/client-packages/{$id}")->assertForbidden();
        $this->getJson('/api/admin/package-templates')->assertForbidden();
        $this->postJson('/api/admin/package-templates', [])->assertForbidden();
        $this->putTemplate(['is_active' => false])->assertForbidden();
        $this->pay($id)->assertForbidden();
        $this->deleteJson("/api/admin/payments/{$payment}")->assertForbidden();

        $this->visit($id)->assertOk();
        $this->assertBalance($id, 4, 'ACTIVE');
        $this->assertDatabaseHas('package_operations', ['client_package_id' => $id, 'type' => 'DEDUCTED', 'user_name' => 'Мастер']);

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
        $this->putTemplate(['service_id' => null])->assertUnprocessable()->assertJsonValidationErrors('service_id');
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
            'expires_at' => '2027-03-09T00:00:00Z',
            'service_id' => $this->laser->id,
            'purchased_on' => '2027-01-11',
            'client_id' => 999,
            'purchased_amount' => -1,
        ] as $field => $value) {
            $this->postJson('/api/admin/client-packages', $this->assignment([$field => $value]))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->postJson('/api/admin/client-packages', $this->assignment(['purchased_on' => '2026-10-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('purchased_on');
        $this->postJson('/api/admin/client-packages', $this->assignment(['package_template_id' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('service_id');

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

        $free = $this->assign(['package_template_id' => null, 'service_id' => $this->massage->id, 'name' => 'Hand-made']);
        $this->visit($free)->assertUnprocessable();
        $this->visit($free, ['service_id' => $this->massage->id])->assertOk();
        $this->assertBalance($id, 5, 'ACTIVE');
        $this->assertBalance($free, 4, 'ACTIVE');
    }

    public function test_a_procedure_is_taken_only_when_the_client_arrived_and_the_box_is_ticked(): void
    {
        $id = $this->assign();
        foreach (['SCHEDULED', 'CANCELED', 'NO_SHOW'] as $day => $status) {
            $this->visit($id, ['visit_status' => $status, 'starts_at' => "2027-01-2{$day}T10:00:00Z"])->assertOk()
                ->assertJsonPath('data.deduct_from_package', false)->assertJsonPath('data.client_package_id', null);
        }
        $this->postJson('/api/admin/visits', $this->visitBody(null, ['starts_at' => '2027-01-24T10:00:00Z', 'payment_method' => 'CASH']))->assertOk();
        // "Package" as a mere label would settle the visit for nothing.
        $this->postJson('/api/admin/visits', $this->visitBody(null, ['starts_at' => '2027-01-25T10:00:00Z']))
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->assertBalance($id, 5, 'ACTIVE');
        $this->assertDatabaseCount('package_operations', 0);

        $this->visit($id, ['payment_method' => 'CASH'])->assertOk()->assertJsonPath('data.payment_method', 'PACKAGE');
        $this->assertBalance($id, 4, 'ACTIVE');
    }

    public function test_every_return_stays_in_the_history(): void
    {
        $id = $this->assign(['remaining_procedures' => 1]);
        $visit = $this->visit($id, ['visit_status' => 'SCHEDULED'])->assertOk()->json('data.id');
        $steps = [
            [$id, 'ARRIVED', 0], [$id, 'ARRIVED', 0], [$id, 'CANCELED', 1], [$id, 'CANCELED', 1],
            [$id, 'ARRIVED', 0], [$id, 'NO_SHOW', 1], [$id, 'ARRIVED', 0], [null, 'ARRIVED', 1], [$id, 'ARRIVED', 0],
        ];
        foreach ($steps as [$package, $status, $left]) {
            $this->putVisit($visit, $package, ['visit_status' => $status, 'payment_method' => $package ? 'PACKAGE' : 'CASH'])->assertOk();
            $this->assertBalance($id, $left, $left ? 'ACTIVE' : 'EXHAUSTED');
        }
        $this->deleteJson("/api/admin/visits/{$visit}")->assertOk();
        $this->assertBalance($id, 1, 'ACTIVE');
        $this->assertDatabaseCount('package_redemptions', 0);

        $history = $this->getJson("/api/admin/client-packages/{$id}")->assertOk()->json('data.history');
        $this->assertSame([1, -1, 1, -1, 1, -1, 1, -1], array_column($history, 'procedures'));
        $this->assertSame('Визит удалён', $history[0]['note']);
        $this->assertSame('Отметка о списании снята', $history[2]['note']);
        $this->assertSame([$visit], array_values(array_unique(array_column($history, 'visit_id'))));
    }

    public function test_the_history_cannot_be_rewritten(): void
    {
        $this->visit($this->assign())->assertOk();
        $operation = PackageOperation::query()->sole();
        foreach ([fn () => $operation->update(['note' => 'x']), fn () => $operation->delete()] as $change) {
            try {
                $change();
                $this->fail('The log must be append-only.');
            } catch (\LogicException) {
                $this->assertDatabaseHas('package_operations', ['id' => $operation->id, 'note' => null]);
            }
        }
    }

    public function test_a_change_of_term_and_a_cancellation_are_logged(): void
    {
        $id = $this->assign();
        $this->putPackage($id, ['expires_at' => '2027-06-30T18:00:00Z'])->assertOk();
        $this->putPackage($id, ['status' => 'CANCELED'])->assertOk();
        $this->putPackage($id, [])->assertOk();
        $this->putPackage($id, [])->assertOk();
        $log = PackageOperation::query()->orderBy('id')->get();
        $this->assertSame(['TERM_CHANGED', 'CANCELED', 'REOPENED'], $log->pluck('type')->all());
        $this->assertSame('до 10.04.2027 23:59 → до 30.06.2027 20:00', $log[0]->note);
    }

    public function test_the_term_counts_from_the_purchase_day_and_is_a_snapshot(): void
    {
        $body = $this->assignment(['purchased_on' => '2026-12-20']);
        $id = $this->postJson('/api/admin/client-packages', $body)->assertSuccessful()->json('data.id');
        // 20.12.2026 + 90 days, through the end of the salon day.
        $this->assertSame('2027-03-20 22:59:59', ClientPackage::query()->findOrFail($id)->expires_at->toDateTimeString());

        $this->putTemplate(['duration_days' => 5, 'name' => 'Changed'])->assertOk();
        $this->postJson('/api/admin/client-packages', $body)->assertSuccessful()->assertJsonPath('data.id', $id);
        $this->getJson("/api/admin/client-packages/{$id}")->assertJsonPath('data.validity_days', 90)
            ->assertJsonPath('data.purchased_on', '2026-12-20')->assertJsonPath('data.expires_at', '2027-03-20T22:59:59+00:00');

        $this->visit($id, ['starts_at' => '2027-03-21T10:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $this->visit($id, ['starts_at' => '2027-03-20T21:00:00Z'])->assertOk();
    }

    public function test_money_for_a_package_is_counted_once(): void
    {
        $id = $this->assign();
        $state = fn () => $this->getJson("/api/admin/client-packages/{$id}")->json('data.payment_state');
        $this->assertSame('UNPAID', $state());

        $this->pay($id, ['amount' => 100])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $this->pay($id, ['payment_method' => 'PACKAGE'])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $other = Client::query()->create(['full_name' => 'Other', 'phone' => '+421900000002']);
        $this->pay($id, ['client_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $key = (string) Str::uuid();
        $payment = $this->pay($id, ['idempotency_key' => $key])->assertSuccessful()->json('data.id');
        $this->pay($id, ['idempotency_key' => $key])->assertSuccessful()->assertJsonPath('data.id', $payment);
        $this->pay($id)->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $this->assertSame('PAID', $state());

        $visit = $this->visit($id)->assertOk()->json('data.id');
        $this->postJson('/api/admin/payments', ['idempotency_key' => (string) Str::uuid(), 'client_id' => $this->client->id, 'visit_id' => $visit,
            'amount' => 50, 'payment_method' => 'CASH', 'paid_at' => '2027-01-12T11:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('visit_id');
        $this->assertClientBalance(0);

        // An ordinary visit is still charged.
        $this->postJson('/api/admin/visits', $this->visitBody(null, ['starts_at' => '2027-01-12T15:00:00Z', 'price' => 30, 'payment_method' => 'CASH']))->assertOk();
        $this->assertClientBalance(-30);

        $this->getJson('/api/admin/stats?from=2027-01-10&to=2027-01-12')->assertOk()
            ->assertJsonPath('summary.revenue', 200)->assertJsonPath('summary.checks_count', 1)
            ->assertJsonPath('reports.services.0.revenue', 80)->assertJsonPath('reports.services.0.package_value', 50)
            ->assertJsonPath('reports.clients.0.charges', 30)->assertJsonPath('reports.clients.0.package_value', 50)
            ->assertJsonPath('reports.clients.0.payments', 200);

        // No automatic refund: the received money stays where it was.
        $this->putPackage($id, ['status' => 'CANCELED'])->assertOk();
        $this->assertDatabaseHas('payments', ['id' => $payment, 'amount' => 200, 'deleted_at' => null]);
        $this->assertClientBalance(-30);
        $this->putJson("/api/admin/payments/{$payment}", ['client_id' => $this->client->id, 'amount' => 1, 'payment_method' => 'CASH', 'paid_at' => '2027-01-10T10:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->deleteJson("/api/admin/payments/{$payment}")->assertOk();
        $this->assertSame('UNPAID', $state());
    }

    public function test_a_visit_with_its_own_payment_does_not_take_a_procedure_too(): void
    {
        $id = $this->assign();
        $visit = $this->postJson('/api/admin/visits', $this->visitBody(null, ['payment_method' => 'CASH']))->assertOk()->json('data.id');
        Payment::query()->create(['client_id' => $this->client->id, 'visit_id' => $visit, 'amount' => 50, 'payment_method' => 'CASH', 'paid_at' => now()]);
        $this->putVisit($visit, $id)->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $this->assertBalance($id, 5, 'ACTIVE');
        $this->assertClientBalance(0);
    }

    public function test_old_records_keep_their_numbers(): void
    {
        [$old, $visit] = $this->oldDeduction('ARRIVED');
        Payment::query()->create(['client_id' => $this->client->id, 'amount' => 300, 'payment_method' => 'CARD', 'paid_at' => now()]);
        $this->assertClientBalance(250);
        $this->getJson("/api/admin/client-packages/{$old}")->assertJsonPath('data.payment_state', 'LEGACY')
            ->assertJsonPath('data.history.0.note', 'Списано до ведения журнала, автор не записан')->assertJsonPath('data.service', null);
        $this->pay($old, ['amount' => 300])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');

        $this->putVisit($visit, $old, ['master_comment' => 'note'])->assertOk();
        $this->assertClientBalance(250);
        $this->assertBalance($old, 4, 'ACTIVE');
        $this->assertDatabaseCount('package_operations', 0);

        // A new deduction from the same package follows the new rule; the old visit stays charged.
        $this->visit($old, ['starts_at' => '2027-01-13T10:00:00Z'])->assertOk();
        $this->assertClientBalance(250);

        $this->putVisit($visit, null, ['visit_status' => 'CANCELED'])->assertOk();
        $this->assertDatabaseHas('package_operations', ['visit_id' => $visit, 'type' => 'RETURNED', 'service_name' => 'Laser']);
        $history = collect($this->getJson("/api/admin/client-packages/{$old}")->json('data.history'))->where('visit_id', $visit)->values();
        // Both sides stay: the original without an invented author, the return with its real one.
        $this->assertSame([['RETURNED', 1], ['DEDUCTED', -1]], $history->map(fn (array $row): array => [$row['type'], $row['procedures']])->all());
        $this->assertSame([auth()->user()->name, null], $history->pluck('user_name')->all());
        $this->assertSame('2026-11-01T08:00:00+00:00', $history[1]['created_at']);
        $this->assertDatabaseCount('package_operations', 2);
        $this->assertBalance($old, 4, 'ACTIVE');
    }

    public function test_an_old_deduction_of_a_scheduled_visit_stays_until_its_status_changes(): void
    {
        [$old, $visit] = $this->oldDeduction('SCHEDULED');
        $this->putVisit($visit, $old, ['visit_status' => 'SCHEDULED', 'master_comment' => 'note'])->assertOk();
        $this->assertBalance($old, 4, 'ACTIVE');
        $this->putVisit($visit, $old, ['visit_status' => 'ARRIVED'])->assertOk();
        $this->assertBalance($old, 4, 'ACTIVE');
        $this->assertClientBalance(0);
        $this->putVisit($visit, $old, ['visit_status' => 'NO_SHOW'])->assertOk();
        $this->assertBalance($old, 5, 'ACTIVE');
    }

    public function test_an_old_deduction_of_a_scheduled_visit_gives_no_right_to_a_new_one(): void
    {
        [$old, $visit] = $this->oldDeduction('SCHEDULED');
        $new = $this->assign();
        $this->putVisit($visit, $new, ['visit_status' => 'SCHEDULED'])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $this->assertBalance($old, 4, 'ACTIVE');
        $this->assertBalance($new, 5, 'ACTIVE');
        $this->assertDatabaseCount('package_operations', 0);

        $this->putVisit($visit, $old, ['visit_status' => 'SCHEDULED', 'starts_at' => '2027-01-14T10:00:00Z'])->assertOk();
        $this->assertBalance($old, 4, 'ACTIVE');
        $this->putVisit($visit, $new, ['visit_status' => 'ARRIVED'])->assertOk();
        $this->assertBalance($old, 5, 'ACTIVE');
        $this->assertBalance($new, 4, 'ACTIVE');
    }

    public function test_a_canceled_package_does_not_settle_an_old_visit_that_becomes_arrived(): void
    {
        [$old, $visit] = $this->oldDeduction('SCHEDULED');
        $this->putPackage($old, ['status' => 'CANCELED', 'expires_at' => null])->assertOk();
        $this->putVisit($visit, $old, ['visit_status' => 'SCHEDULED', 'master_comment' => 'note'])->assertOk();
        $this->putVisit($visit, $old, ['visit_status' => 'ARRIVED'])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $this->assertDatabaseHas('visits', ['id' => $visit, 'visit_status' => 'SCHEDULED']);
    }

    public function test_a_visit_must_be_inside_the_term_also_when_it_is_moved(): void
    {
        $id = $this->assign();
        // Bought on 10.01: the salon day starts at 23:00 UTC of the day before.
        $this->visit($id, ['starts_at' => '2027-01-09T22:59:00Z'])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $visit = $this->visit($id, ['starts_at' => '2027-01-09T23:00:00Z'])->assertOk()->json('data.id');

        // 10.01 + 90 days = 10.04, summer time.
        foreach (['2027-01-09T22:59:00Z', '2027-04-10T22:00:00Z'] as $outside) {
            $this->putVisit($visit, $id, ['starts_at' => $outside])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        }
        $this->putVisit($visit, $id, ['starts_at' => '2027-04-10T21:00:00Z'])->assertOk();
        $this->assertDatabaseHas('package_redemptions', ['visit_id' => $visit, 'redeemed_at' => '2027-04-10 21:00:00']);

        // Two visits at one time are one visit sent twice, also after a move.
        $other = $this->visit($id)->assertOk()->json('data.id');
        $this->putVisit($other, $id, ['starts_at' => '2027-04-10T21:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');
        $this->assertBalance($id, 3, 'ACTIVE');
    }

    public function test_a_stale_form_cannot_undo_a_deduction(): void
    {
        $id = $this->assign();
        $cash = $this->visitBody(null, ['payment_method' => 'CASH']);
        $visit = $this->postJson('/api/admin/visits', $cash)->assertOk()->json('data.id');
        $url = "/api/admin/visits/{$visit}";
        $opened = $this->getJson($url)->json('data.revision');
        $deduct = [...$this->visitBody($id, []), 'revision' => $opened];
        $this->putJson($url, $deduct)->assertOk();
        $this->assertClientBalance(0);

        // The second tab, and a client that knows no revisions.
        $this->putJson($url, [...$cash, 'master_comment' => 'stale', 'revision' => $opened])->assertConflict();
        $this->putJson($url, [...$cash, 'master_comment' => 'stale'])->assertConflict();
        $this->assertClientBalance(0);
        $this->assertBalance($id, 4, 'ACTIVE');

        // A lost answer: the same edit again is safe.
        $this->putJson($url, $deduct)->assertOk()->assertJsonPath('data.client_package_id', $id);
        $this->assertDatabaseCount('package_operations', 1);
        // Without a revision everything but the deduction can still be edited.
        $this->putJson($url, $this->visitBody($id, ['master_comment' => 'old client']))->assertOk();

        $return = [...$cash, 'revision' => $this->getJson($url)->json('data.revision')];
        $this->putJson($url, $return)->assertOk();
        $this->putJson($url, $return)->assertOk();
        $this->assertBalance($id, 5, 'ACTIVE');
        // The late retry of the first edit must not deduct again.
        $this->putJson($url, $deduct)->assertConflict();
        $this->assertBalance($id, 5, 'ACTIVE');
        $this->assertDatabaseCount('package_operations', 2);
    }

    public function test_a_master_never_sees_a_package_payment(): void
    {
        $payment = $this->pay($this->assign())->assertSuccessful()->json('data.id');
        $ordinary = Payment::query()->create(['client_id' => $this->client->id, 'amount' => 30, 'payment_method' => 'CASH', 'paid_at' => now()])->id;
        $this->visit(ClientPackage::query()->sole()->id)->assertOk();
        $period = 'from=2027-01-10&to=2027-01-12';
        $card = "clients/{$this->client->id}";
        $lists = [$card => 'payments', "payments?client_id={$this->client->id}" => 'data', "finance?{$period}" => 'payments'];
        foreach ($lists as $url => $key) {
            $this->assertEqualsCanonicalizing([$ordinary, $payment], array_column($this->getJson("/api/admin/{$url}")->assertOk()->json($key), 'id'), $url);
        }
        $this->getJson("/api/admin/stats?{$period}")->assertOk()->assertJsonPath('reports.clients.0.payments', 230)
            ->assertJsonPath('summary.revenue', 230);

        // A master keeps only the client card: no journal, no salon reports.
        $this->actingAs(User::factory()->create(['role' => UserRole::MASTER]));
        $this->assertSame([$ordinary], array_column($this->getJson("/api/admin/{$card}")->assertOk()->json('payments'), 'id'));
        foreach (["payments?client_id={$this->client->id}", "finance?{$period}", "stats?{$period}", "payments/{$payment}", "payments/{$ordinary}"] as $url) {
            $this->getJson("/api/admin/{$url}")->assertForbidden();
        }
    }

    public function test_an_old_visit_still_names_its_deleted_package(): void
    {
        [$old, $visit] = $this->oldDeduction('ARRIVED');
        ClientPackage::query()->findOrFail($old)->delete();
        $this->getJson("/api/admin/visits/{$visit}")->assertJsonPath('data.client_package.id', $old);
        $this->putVisit($visit, $old, ['master_comment' => 'note'])->assertOk();
        $this->assertDatabaseCount('package_redemptions', 1);
    }

    public function test_an_old_template_without_a_service_can_only_be_switched_off(): void
    {
        $this->template->update(['service_id' => null]);
        $this->postJson('/api/admin/client-packages', $this->assignment())->assertUnprocessable()->assertJsonValidationErrors('package_template_id');
        $this->putTemplate(['name' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('service_id');
        $this->putTemplate(['is_active' => false])->assertOk();
    }

    public function test_a_visit_already_paid_by_a_package_stays_editable_when_the_package_ends(): void
    {
        $id = $this->assign();
        $visit = $this->visit($id)->assertOk()->json('data.id');
        $this->travelTo('2027-05-01 09:00:00');

        $this->putVisit($visit, $id, ['master_comment' => 'late note'])->assertOk()->assertJsonPath('data.master_comment', 'late note');
        $this->assertBalance($id, 4, 'ACTIVE');
        $this->visit($id, ['starts_at' => '2027-05-02T10:00:00Z'])->assertUnprocessable()->assertJsonValidationErrors('client_package_id');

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
        $this->assertDatabaseCount('package_operations', 1);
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
            ->assertJsonPath('packages.0.history.0.type', 'DEDUCTED')
            ->assertJsonPath('packages.0.history.0.visit_id', $visit)
            ->assertJsonPath('packages.0.history.0.remaining_after', 4)
            ->assertJsonPath('packages.0.history.0.service_name', 'Laser');
    }

    /** Rows as the previous version wrote them: no service, purchase day, log or mark on the deduction. */
    private function oldDeduction(string $status): array
    {
        $package = ClientPackage::query()->create(['client_id' => $this->client->id, 'name' => 'Old', 'total_procedures' => 5,
            'remaining_procedures' => 4, 'purchased_amount' => 300, 'status' => 'ACTIVE']);
        $visit = Visit::query()->create([...$this->visitBody($package->id, ['visit_status' => $status]), 'duration_minutes' => 60]);
        $package->redemptions()->create(['visit_id' => $visit->id, 'procedures_deducted' => 1, 'redeemed_at' => $visit->starts_at])
            ->forceFill(['created_at' => '2026-11-01 08:00:00'])->save();

        return [$package->id, $visit->id];
    }

    private function pay(int $packageId, array $data = [])
    {
        return $this->postJson('/api/admin/payments', ['idempotency_key' => (string) Str::uuid(), 'client_id' => $this->client->id,
            'client_package_id' => $packageId, 'amount' => 200, 'payment_method' => 'CARD', 'paid_at' => '2027-01-10T08:00:00Z', ...$data]);
    }

    private function assertClientBalance(int|float $expected): void
    {
        $this->assertEquals($expected, app(FinanceService::class)->clientBalance($this->client->id));
    }

    private function assignment(array $data = []): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'client_id' => $this->client->id,
            'package_template_id' => $this->template->id,
            'purchased_on' => '2027-01-10',
            'name' => 'Laser 5',
            'total_procedures' => 5,
            'remaining_procedures' => 5,
            'purchased_amount' => 200,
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

    /** Like the form: from the version of the visit that is saved now. */
    private function putVisit(int $id, ?int $packageId, array $data = [])
    {
        return $this->putJson("/api/admin/visits/{$id}", [
            ...$this->visitBody($packageId, $data),
            'revision' => $this->getJson("/api/admin/visits/{$id}")->json('data.revision'),
        ]);
    }

    private function assertBalance(int $id, int $remaining, string $status): void
    {
        $package = ClientPackage::query()->findOrFail($id);
        $this->assertSame([$remaining, $status], [$package->remaining_procedures, $package->status->value]);
    }
}
