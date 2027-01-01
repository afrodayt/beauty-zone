<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminFinanceAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_an_admin_reads_and_changes_the_ledger_while_a_master_takes_payments(): void
    {
        $client = Client::query()->create(['full_name' => 'Synthetic A', 'phone' => '+421000002041']);
        $payment = Payment::query()->create(['client_id' => $client->id, 'amount' => 60, 'payment_method' => 'CASH', 'paid_at' => '2027-01-15 10:00:00']);
        $expense = Expense::query()->create(['type' => 'SALARY', 'amount' => 20, 'date' => '2027-01-15']);
        $period = 'from=2027-01-15&to=2027-01-15';
        $reads = ["stats?{$period}", "finance?{$period}", 'payments', "payments/{$payment->id}", 'expenses', "expenses/{$expense->id}"];
        $intent = fn (array $data): array => ['idempotency_key' => (string) Str::uuid(), ...$data];
        $money = ['client_id' => $client->id, 'amount' => 30, 'payment_method' => 'CARD', 'paid_at' => '2027-01-15T12:00:00Z'];
        $salary = ['type' => 'SALARY', 'amount' => 99, 'date' => '2027-01-15'];
        $writes = fn (): array => [
            ['putJson', "payments/{$payment->id}", [...$money, 'amount' => 1]],
            ['deleteJson', "payments/{$payment->id}", []],
            ['postJson', 'expenses', $intent($salary)],
            ['putJson', "expenses/{$expense->id}", $salary],
            ['deleteJson', "expenses/{$expense->id}", []],
        ];
        $ledger = fn (): array => [
            Payment::withTrashed()->orderBy('id')->get()->toArray(),
            Expense::withTrashed()->orderBy('id')->get()->toArray(),
        ];
        $before = $ledger();

        foreach ($reads as $url) {
            $this->getJson("/api/admin/{$url}")->assertUnauthorized();
        }
        foreach ([...$writes(), ['postJson', 'payments', $intent($money)]] as [$method, $url, $data]) {
            $this->{$method}("/api/admin/{$url}", $data)->assertUnauthorized();
        }

        $this->actingAs(User::factory()->create(['role' => UserRole::MASTER]));
        foreach ($reads as $url) {
            $this->getJson("/api/admin/{$url}")->assertForbidden();
        }
        foreach ($writes() as [$method, $url, $data]) {
            $this->{$method}("/api/admin/{$url}", $data)->assertForbidden();
        }
        $this->assertSame($before, $ledger());

        // Ordinary intake with a safe retry; package payments are refused, see AdminPackageTest.
        $body = $intent($money);
        $id = $this->postJson('/api/admin/payments', $body)->assertSuccessful()->json('data.id');
        $this->postJson('/api/admin/payments', $body)->assertSuccessful()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('payments', 2);

        $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN]));
        foreach ($reads as $url) {
            $this->getJson("/api/admin/{$url}")->assertOk();
        }
        $this->getJson("/api/admin/finance?{$period}")->assertJsonPath('summary.revenue', 90)->assertJsonPath('summary.expenses', 20);
    }

    public function test_a_master_retrying_a_payment_an_admin_deleted_gets_a_conflict_without_a_new_entry(): void
    {
        $client = Client::query()->create(['full_name' => 'Synthetic B', 'phone' => '+421000002042']);
        $body = ['idempotency_key' => (string) Str::uuid(), 'client_id' => $client->id, 'amount' => 30, 'payment_method' => 'CARD', 'paid_at' => '2027-01-15T12:00:00Z'];
        $master = User::factory()->create(['role' => UserRole::MASTER]);

        $id = $this->actingAs($master)->postJson('/api/admin/payments', $body)->assertSuccessful()->json('data.id');
        $this->actingAs(User::factory()->create(['role' => UserRole::ADMIN]))->deleteJson("/api/admin/payments/{$id}")->assertSuccessful();

        $this->actingAs($master)->postJson('/api/admin/payments', $body)
            ->assertConflict()
            ->assertJsonPath('message', 'Эта операция уже использована или отменена. Уточните её результат перед новой записью.');
        $this->assertDatabaseCount('payments', 1);
        $this->assertSoftDeleted('payments', ['id' => $id]);
    }
}
