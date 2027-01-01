<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AdminLoginSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'synthetic-login@example.test';

    private const PASSWORD = 'SyntheticPassword123';

    private const ERROR = 'Неверный e-mail или пароль.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->freezeTime();
        // Independent of whatever TRUSTED_PROXIES the machine running the tests has.
        config(['trustedproxy.proxies' => []]);
    }

    private function user(): User
    {
        return User::factory()->create([
            'email' => self::EMAIL,
            'password' => Hash::make(self::PASSWORD),
            'role' => UserRole::ADMIN,
        ]);
    }

    private function login(
        string $password = 'wrong-password',
        string $email = self::EMAIL,
        string $ip = '203.0.113.10',
        array $headers = [],
    ): TestResponse {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->post('/admin/login', ['email' => $email, 'password' => $password], $headers);
    }

    private function assertRefused(TestResponse $response): void
    {
        $response->assertStatus(302)->assertSessionHasErrors(['email' => self::ERROR]);
        $this->assertGuest();
    }

    private function assertThrottled(TestResponse $response): void
    {
        $response->assertStatus(429)->assertHeader('Retry-After', '60');
        $this->assertGuest();
    }

    public function test_pair_limit_blocks_even_the_right_password_and_recovers(): void
    {
        $user = $this->user();

        for ($i = 0; $i < 5; $i++) {
            $this->assertRefused($this->login(email: $i % 2 ? strtoupper(self::EMAIL) : self::EMAIL));
        }

        $this->assertThrottled($this->login(self::PASSWORD));

        $this->travel(61)->seconds();
        $this->login(self::PASSWORD)->assertRedirect('/admin');
        $this->assertAuthenticatedAs($user);
    }

    public function test_unknown_account_gets_the_same_answers(): void
    {
        $this->user();

        foreach ([self::EMAIL => '203.0.113.10', 'nobody@example.test' => '203.0.113.11'] as $email => $ip) {
            for ($i = 0; $i < 5; $i++) {
                $this->assertRefused($this->login(email: $email, ip: $ip));
            }

            $this->assertThrottled($this->login(email: $email, ip: $ip));
        }
    }

    public function test_account_limit_counts_across_addresses_and_recovers(): void
    {
        $user = $this->user();

        for ($i = 1; $i <= 10; $i++) {
            $this->assertRefused($this->login(ip: "198.51.100.{$i}"));
        }

        $this->assertThrottled($this->login(self::PASSWORD, ip: '198.51.100.50'));

        $this->travel(61)->seconds();
        $this->login(self::PASSWORD, ip: '198.51.100.50')->assertRedirect('/admin');
        $this->assertAuthenticatedAs($user);
    }

    public function test_one_blocked_address_does_not_lock_the_account_for_others(): void
    {
        $user = $this->user();

        for ($i = 0; $i < 20; $i++) {
            $this->login();
        }

        $this->login(self::PASSWORD, ip: '198.51.100.1')->assertRedirect('/admin');
        $this->assertAuthenticatedAs($user);
    }

    public function test_successful_login_clears_the_account_counters(): void
    {
        $this->user();

        for ($round = 0; $round < 3; $round++) {
            for ($i = 0; $i < 4; $i++) {
                $this->assertRefused($this->login());
            }

            $this->login(self::PASSWORD)->assertRedirect('/admin');
            $this->post('/admin/logout')->assertRedirect(route('login'));
            $this->assertGuest();
        }
    }

    public function test_address_limit_covers_different_accounts(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->assertRefused($this->login(email: "synthetic-{$i}@example.test"));
        }

        $this->login(email: 'synthetic-last@example.test')->assertStatus(429)->assertHeader('Retry-After');

        $this->travel(61)->seconds();
        $this->assertRefused($this->login(email: 'synthetic-last@example.test'));
    }

    public function test_session_is_renewed_and_remember_me_still_works(): void
    {
        $user = $this->user();

        $this->withSession(['_token' => 'token-before-login'])
            ->post('/admin/login', ['email' => self::EMAIL, 'password' => self::PASSWORD, 'remember' => '1'])
            ->assertRedirect('/admin')
            ->assertCookie(Auth::guard('web')->getRecallerName());

        $this->assertAuthenticatedAs($user);
        $this->assertNotSame('token-before-login', session()->token());
    }

    public function test_login_still_requires_the_csrf_token(): void
    {
        $user = $this->user();
        // The framework skips the check in unit tests; switch it back on.
        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $credentials = ['email' => self::EMAIL, 'password' => self::PASSWORD];

        $this->post('/admin/login', $credentials)->assertStatus(419);
        $this->assertGuest();

        $this->withSession(['_token' => 'synthetic-token'])
            ->post('/admin/login', [...$credentials, '_token' => 'synthetic-token'])
            ->assertRedirect('/admin');
        $this->assertAuthenticatedAs($user);
    }

    public function test_malformed_input_is_refused_without_breaking_the_login_page(): void
    {
        foreach ([
            ['email' => ['a@example.test'], 'password' => self::PASSWORD],
            ['email' => self::EMAIL, 'password' => ['x']],
            ['email' => str_repeat('a', 250).'@example.test', 'password' => self::PASSWORD],
            ['email' => self::EMAIL, 'password' => str_repeat('a', 256)],
        ] as $input) {
            $this->post('/admin/login', $input)->assertStatus(302)->assertSessionHasErrors();
            $this->get('/admin/login')->assertOk();
            $this->assertGuest();
        }
    }

    public function test_direct_client_cannot_reset_limits_with_forwarded_headers(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->assertRefused($this->login(headers: ['X-Forwarded-For' => "192.0.2.{$i}"]));
        }

        $this->assertThrottled($this->login(headers: ['X-Forwarded-For' => '192.0.2.99']));

        for ($i = 1; $i <= 10; $i++) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
                ->postJson('/objednavka', [], ['X-Forwarded-For' => "192.0.2.{$i}"]);
            $this->assertNotSame(429, $response->getStatusCode());
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
            ->postJson('/objednavka', [], ['X-Forwarded-For' => '192.0.2.99'])
            ->assertStatus(429);
    }

    public function test_forwarded_headers_count_only_from_a_trusted_proxy(): void
    {
        Route::get('/synthetic-proxy-probe', static fn (Request $request): array => [
            'ip' => $request->ip(), 'secure' => $request->isSecure(),
        ]);
        config(['trustedproxy.proxies' => ['10.0.0.0/8']]);
        $headers = ['X-Forwarded-For' => '192.0.2.1', 'X-Forwarded-Proto' => 'https'];

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->getJson('http://localhost/synthetic-proxy-probe', $headers)
            ->assertExactJson(['ip' => '203.0.113.10', 'secure' => false]);
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
            ->getJson('http://localhost/synthetic-proxy-probe', $headers)
            ->assertExactJson(['ip' => '192.0.2.1', 'secure' => true]);

        for ($i = 0; $i < 5; $i++) {
            $this->assertRefused($this->login(ip: '10.1.2.3', headers: ['X-Forwarded-For' => '192.0.2.1']));
        }

        $this->assertThrottled($this->login(ip: '10.1.2.3', headers: ['X-Forwarded-For' => '192.0.2.1']));
        $this->assertRefused($this->login(ip: '10.1.2.3', headers: ['X-Forwarded-For' => '192.0.2.2']));
    }

    public function test_trusted_proxy_config_reads_only_the_explicit_value(): void
    {
        $previous = $_SERVER['TRUSTED_PROXIES'] ?? null;

        try {
            foreach (['' => [], ' 10.0.0.0/8, 192.0.2.10 ,' => ['10.0.0.0/8', '192.0.2.10'], '*' => '*'] as $value => $expected) {
                $_SERVER['TRUSTED_PROXIES'] = $value;
                $this->assertSame($expected, (require config_path('trustedproxy.php'))['proxies']);
            }
        } finally {
            if ($previous === null) {
                unset($_SERVER['TRUSTED_PROXIES']);
            } else {
                $_SERVER['TRUSTED_PROXIES'] = $previous;
            }
        }
    }

    public function test_new_account_password_limits_and_hash_like_value(): void
    {
        $this->actingAs($this->user());
        $create = fn (string $password, string $email): TestResponse => $this->post(
            '/api/admin/users',
            ['name' => 'Synthetic account', 'email' => $email, 'role' => 'MASTER', 'password' => $password],
            ['Accept' => 'application/json'],
        );

        foreach ([
            str_repeat('a', 11), str_repeat('a', 73), str_repeat('я', 37), str_repeat(' ', 12),
            "synthetic\0password", "synthetic-\xB1\x31-password",
        ] as $password) {
            $create($password, 'refused@example.test')->assertStatus(422)->assertJsonValidationErrors('password');
        }

        $this->assertDatabaseCount('users', 1);

        $hashLike = password_hash('synthetic', PASSWORD_BCRYPT, ['cost' => 4]);

        foreach ([str_repeat('a', 12), str_repeat('я', 36), ' '.str_repeat('b', 12).' ', $hashLike] as $i => $password) {
            $id = $create($password, "accepted-{$i}@example.test")->assertCreated()->json('data.id');
            $user = User::query()->findOrFail($id);

            $this->assertNotSame($password, $user->getRawOriginal('password'));
            $this->assertTrue(Hash::check($password, $user->password));
        }
    }

    public function test_user_list_page_size_is_bounded(): void
    {
        $this->actingAs($this->user());
        User::factory()->count(100)->create();

        $this->getJson('/api/admin/users?per_page=1000')
            ->assertOk()->assertJsonPath('meta.per_page', 100)->assertJsonCount(100, 'data');
        $this->getJson('/api/admin/users?per_page=0')->assertOk()->assertJsonPath('meta.per_page', 1);
        $this->getJson('/api/admin/users?per_page=-5')->assertOk()->assertJsonPath('meta.per_page', 1);
    }
}
