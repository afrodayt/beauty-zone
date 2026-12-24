<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminUserAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/users';

    private function accountPayload(string $role = 'ADMIN', string $email = 'synthetic-new@example.test'): array
    {
        return [
            'name' => 'Synthetic new account',
            'email' => $email,
            'role' => $role,
            'password' => 'SyntheticPassword123',
        ];
    }

    public function test_guest_and_master_cannot_enumerate_or_create_accounts(): void
    {
        $admin = User::factory()->create(['role' => UserRole::ADMIN, 'email' => 'synthetic-owner@example.test']);
        $master = User::factory()->create(['role' => UserRole::MASTER, 'email' => 'synthetic-master@example.test']);
        $this->getJson(self::URL)->assertUnauthorized();
        $this->postJson(self::URL, $this->accountPayload())->assertUnauthorized();

        $this->actingAs($master);
        $this->getJson(self::URL.'?search='.$admin->email)->assertForbidden()->assertDontSee($admin->email);
        $this->postJson(self::URL, $this->accountPayload())->assertForbidden();
        $this->postJson(self::URL, $this->accountPayload('MASTER'))->assertForbidden();
        // No update/delete endpoints exist or were added (the account-management UI only lists and creates).
        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            $this->json($method, self::URL.'/'.$master->id, $this->accountPayload())->assertNotFound();
        }

        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseHas('users', ['id' => $master->id, 'role' => UserRole::MASTER->value]);
        $this->assertDatabaseMissing('users', ['email' => 'synthetic-new@example.test']);
    }

    public function test_admin_lists_and_creates_accounts_without_exposing_credentials(): void
    {
        $admin = User::factory()->create(['role' => UserRole::ADMIN]);
        $this->actingAs($admin);

        foreach (['MASTER', 'ADMIN'] as $role) {
            $payload = $this->accountPayload($role, strtolower($role).'-synthetic-created@example.test');
            $created = $this->postJson(self::URL, [
                ...$payload, 'remember_token' => 'Untrusted token', 'email_verified_at' => '2025-01-01 00:00:00',
            ])->assertCreated()
                ->assertJsonPath('data.email', $payload['email'])
                ->assertJsonPath('data.role', $role)
                ->assertJsonMissingPath('data.password')
                ->assertJsonMissingPath('data.remember_token')
                ->assertJsonMissingPath('data.email_verified_at')
                ->assertDontSee($payload['password'])
                ->json('data');

            $user = User::query()->findOrFail($created['id']);
            $this->assertTrue(Hash::check($payload['password'], $user->password));
            $this->assertNotSame($payload['password'], $user->password);
            $this->assertNull($user->remember_token);
            $this->assertNull($user->email_verified_at);
        }

        $this->getJson(self::URL.'?role=MASTER')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.role', 'MASTER')
            ->assertJsonPath('data.0.email', 'master-synthetic-created@example.test')
            ->assertJsonMissingPath('data.0.password')
            ->assertJsonMissingPath('data.0.remember_token')
            ->assertJsonMissingPath('data.0.email_verified_at');

        $this->getJson(self::URL)->assertOk()->assertJsonCount(3, 'data');
        $this->assertDatabaseCount('users', 3);
    }

    public function test_master_can_still_read_booking_selectors_without_other_login_identifiers(): void
    {
        $admin = User::factory()->create(['role' => UserRole::ADMIN, 'email' => 'hidden-owner@example.test']);
        $master = User::factory()->create(['role' => UserRole::MASTER, 'name' => 'Master A', 'email' => 'hidden-master-a@example.test']);
        $other = User::factory()->create(['role' => UserRole::MASTER, 'name' => 'Master B', 'email' => 'hidden-master-b@example.test']);
        $this->actingAs($master);

        $data = $this->getJson('/api/admin/meta')
            ->assertOk()
            ->assertDontSee($admin->email)
            ->assertDontSee($master->email)
            ->assertDontSee($other->email)
            ->json('masters');

        $this->assertSame([
            ['id' => $master->id, 'name' => 'Master A', 'all_services' => true, 'service_ids' => []],
            ['id' => $other->id, 'name' => 'Master B', 'all_services' => true, 'service_ids' => []],
        ], $data);
        $this->getJson('/api/admin/calendar?view=day&date=2027-01-15')->assertOk();
        $this->getJson('/api/admin/clients')->assertOk();
    }
}
