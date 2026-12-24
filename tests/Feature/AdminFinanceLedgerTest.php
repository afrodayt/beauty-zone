<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminFinanceLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Client $a;

    private Client $b;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN]));
        $this->a = Client::query()->create(['full_name' => 'Synthetic A', 'phone' => '+421000002041']);
        $this->b = Client::query()->create(['full_name' => 'Synthetic B', 'phone' => '+421000002042']);
        $this->service = Service::query()->create(['name' => 'Laser', 'code' => 'synthetic', 'duration_minutes' => 60, 'base_price' => 100]);
    }

    private function payment(array $changes = []): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(), 'client_id' => $this->a->id, 'visit_id' => null,
            'amount' => 60, 'payment_method' => 'CASH', 'paid_at' => '2027-01-15T00:30:00+01:00',
            'note' => 'Synthetic payment', ...$changes,
        ];
    }

    private function visit(array $changes = []): array
    {
        return [
            'client_id' => $this->a->id, 'service_id' => $this->service->id, 'zone' => 'Test',
            'starts_at' => '2027-01-15T10:00:00Z', 'price' => 100,
            'payment_method' => 'CASH', 'visit_status' => 'ARRIVED', ...$changes,
        ];
    }

    private function expense(array $changes = []): array
    {
        return ['idempotency_key' => (string) Str::uuid(), 'type' => 'OTHER', 'amount' => 20, 'date' => '2027-01-15', ...$changes];
    }

    public function test_payment_and_expense_retry_do_not_duplicate_or_reuse_different_intent(): void
    {
        $p = $this->payment();
        $id = $this->postJson('/api/admin/payments', $p)->assertSuccessful()->json('data.id');
        $this->postJson('/api/admin/payments', $p)->assertSuccessful()->assertJsonPath('data.id', $id);
        $this->postJson('/api/admin/payments', [...$p, 'amount' => 61])->assertConflict();
        $this->assertDatabaseCount('payments', 1);

        $this->putJson('/api/admin/payments/'.$id, [...$p, 'amount' => 65])->assertOk();
        $this->postJson('/api/admin/payments', $p)->assertSuccessful()->assertJsonPath('data.id', $id);
        $this->assertSame('65.00', Payment::query()->findOrFail($id)->amount);
        $this->deleteJson('/api/admin/payments/'.$id)->assertOk();
        $this->postJson('/api/admin/payments', $p)->assertConflict();
        $this->assertDatabaseCount('payments', 1);

        $e = $this->expense();
        $id = $this->postJson('/api/admin/expenses', $e)->assertSuccessful()->json('data.id');
        $this->postJson('/api/admin/expenses', $e)->assertSuccessful()->assertJsonPath('data.id', $id);
        $this->postJson('/api/admin/expenses', [...$e, 'amount' => 40])->assertConflict();
        $this->assertDatabaseCount('expenses', 1);
    }

    public function test_payment_cannot_link_stale_wrong_archived_or_deleted_client_visit(): void
    {
        $visit = $this->postJson('/api/admin/visits', $this->visit())->assertOk()->json('data.id');
        $this->postJson('/api/admin/payments', $this->payment(['client_id' => $this->b->id, 'visit_id' => $visit]))
            ->assertUnprocessable()->assertJsonValidationErrors('visit_id');
        $this->putJson('/api/admin/visits/'.$visit, $this->visit(['client_id' => $this->b->id]))->assertOk();
        $this->postJson('/api/admin/payments', $this->payment(['visit_id' => $visit]))->assertUnprocessable();
        $p = $this->payment(['client_id' => $this->b->id, 'visit_id' => $visit]);
        $id = $this->postJson('/api/admin/payments', $p)->assertSuccessful()->json('data.id');
        $this->putJson('/api/admin/payments/'.$id, [...$p, 'client_id' => $this->a->id])->assertUnprocessable();
        $this->putJson('/api/admin/visits/'.$visit, $this->visit())->assertUnprocessable();
        $this->assertDatabaseHas('payments', ['id' => $id, 'visit_id' => $visit, 'client_id' => $this->b->id]);
        $this->a->delete();
        $this->postJson('/api/admin/payments', $this->payment())->assertUnprocessable();
        $this->deleteJson('/api/admin/visits/'.$visit)->assertOk();
        $this->postJson('/api/admin/payments', $this->payment(['client_id' => $this->b->id, 'visit_id' => $visit]))->assertUnprocessable();
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_reports_distinguish_received_money_from_arrived_charges_and_return_ledger_arrays(): void
    {
        $this->postJson('/api/admin/visits', $this->visit())->assertOk();
        $this->postJson('/api/admin/visits', $this->visit(['starts_at' => '2027-01-15T13:00:00Z', 'price' => 40, 'visit_status' => 'SCHEDULED']))->assertOk();
        $this->postJson('/api/admin/payments', $this->payment(['paid_at' => '2027-01-16T00:30:00+01:00']))->assertSuccessful();
        $this->postJson('/api/admin/payments', $this->payment(['client_id' => $this->b->id, 'amount' => 50]))->assertSuccessful();
        $this->postJson('/api/admin/expenses', $this->expense())->assertSuccessful();
        $this->b->delete();

        $date = '?from=2027-01-15&to=2027-01-15';
        $this->getJson('/api/admin/finance'.$date)->assertOk()
            ->assertJsonPath('summary.revenue', 50)->assertJsonPath('summary.expenses', 20)->assertJsonPath('summary.profit', 30)
            ->assertJsonCount(1, 'payments')->assertJsonPath('payments.0.client.full_name', 'Synthetic B')
            ->assertJsonCount(1, 'expenses')->assertJsonPath('payments_total', 1);
        $this->getJson('/api/admin/stats'.$date)->assertOk()
            ->assertJsonPath('summary.revenue', 50)->assertJsonPath('reports.services.0.revenue', 100)
            ->assertJsonPath('reports.clients.0.charges', 100)->assertJsonPath('reports.clients.0.payments', 0)
            ->assertJsonPath('reports.daily_finance.0.date', '2027-01-15')->assertJsonPath('reports.daily_finance.0.revenue', 50);
        $this->getJson('/api/admin/stats'.$date.'&service_id=999')->assertOk()->assertJsonPath('summary.revenue', 50)
            ->assertJsonCount(0, 'reports.services');
    }

    public function test_report_dates_are_salon_civil_days_including_dst(): void
    {
        foreach ([
            ['2027-03-28T00:00:00+01:00', 11], ['2027-03-28T23:59:59+02:00', 13],
            ['2027-03-29T00:00:00+02:00', 100], ['2027-10-31T02:30:00+02:00', 17], ['2027-10-31T02:30:00+01:00', 19],
        ] as [$date, $amount]) {
            $this->postJson('/api/admin/payments', $this->payment(['paid_at' => $date, 'amount' => $amount]))->assertSuccessful();
        }
        $this->postJson('/api/admin/expenses', $this->expense(['date' => '2027-03-27']))->assertSuccessful();
        $this->postJson('/api/admin/expenses', $this->expense(['date' => '2027-03-28']))->assertSuccessful();

        $this->getJson('/api/admin/stats?from=2027-03-28&to=2027-03-28')->assertOk()
            ->assertJsonPath('summary.revenue', 24)->assertJsonPath('summary.expenses', 20)
            ->assertJsonPath('reports.daily_finance.0.date', '2027-03-28')->assertJsonPath('reports.daily_finance.0.revenue', 24);
        $this->getJson('/api/admin/stats?from=2027-10-31&to=2027-10-31')->assertOk()
            ->assertJsonPath('summary.revenue', 36)->assertJsonPath('reports.daily_finance.0.revenue', 36);
        $this->getJson('/api/admin/finance?from=2027-02-31')->assertUnprocessable();
        $this->getJson('/api/admin/stats?from=2027-01-02&to=2027-01-01')->assertUnprocessable();
        $this->getJson('/api/admin/stats?from=2027-01-01&to=2028-01-05')->assertUnprocessable();
    }

    public function test_ledger_reports_latest_fifty_and_total_and_index_filters_local_dates(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->postJson('/api/admin/payments', $this->payment(['amount' => 1]))->assertSuccessful();
            $this->postJson('/api/admin/expenses', $this->expense(['amount' => 1]))->assertSuccessful();
        }

        $this->getJson('/api/admin/finance?from=2027-01-15&to=2027-01-15')->assertOk()
            ->assertJsonPath('summary.revenue', 51)->assertJsonPath('summary.expenses', 51)
            ->assertJsonPath('payments_total', 51)->assertJsonPath('expenses_total', 51)
            ->assertJsonCount(50, 'payments')->assertJsonCount(50, 'expenses');

        $this->getJson('/api/admin/payments?from=2027-01-15&to=2027-01-15&per_page=100')->assertOk()
            ->assertJsonCount(51, 'data');
        $this->getJson('/api/admin/expenses?from=2027-01-15&to=2027-01-15&per_page=100')->assertOk()
            ->assertJsonCount(51, 'data');
        $this->getJson('/api/admin/payments?per_page=101')->assertUnprocessable();
        $this->getJson('/api/admin/expenses?from=2027-01-16&to=2027-01-15')->assertUnprocessable();
        $this->postJson('/api/admin/payments', $this->payment(['amount' => 1.001]))->assertUnprocessable();
        $this->postJson('/api/admin/expenses', $this->expense(['date' => '2027-01-15T00:00:00Z']))->assertUnprocessable();
    }
}
