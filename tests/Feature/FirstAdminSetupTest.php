<?php

namespace Tests\Feature;

use App\Console\Commands\CreateFirstAdmin;
use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Database\Seeders\AdminDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

class FirstAdminSetupTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD_PROMPT = 'Password (at least 12 characters)';

    private bool $terminal = true;

    /** Runs before each hidden answer is read. */
    private ?Closure $beforeHiddenAnswer = null;

    protected function setUp(): void
    {
        parent::setUp();

        // Only the terminal check and a hook are replaced; the command itself is the real one.
        $terminal = fn (): bool => $this->terminal;
        $hook = function (string $prompt): void {
            if ($this->beforeHiddenAnswer) {
                ($this->beforeHiddenAnswer)($prompt);
            }
        };

        $this->app->bind(CreateFirstAdmin::class, fn () => new class($terminal, $hook) extends CreateFirstAdmin
        {
            public function __construct(private Closure $terminal, private Closure $hook)
            {
                parent::__construct();
            }

            protected function isTerminal(): bool
            {
                return ($this->terminal)();
            }

            protected function askHidden(string $prompt): string
            {
                ($this->hook)($prompt);

                return parent::askHidden($prompt);
            }
        });
    }

    public function test_default_seeder_writes_nothing(): void
    {
        $before = $this->counts();

        $this->seed();

        $this->assertSame($before, $this->counts());
        $this->assertSame(0, User::query()->count());
    }

    public function test_demo_seeder_refuses_production_and_staging(): void
    {
        $this->user(UserRole::ADMIN);

        foreach (['production', 'staging'] as $environment) {
            $this->app['env'] = $environment;

            $this->assertDemoSeederRefuses("the {$environment} environment");
        }

        $this->app['env'] = 'testing';
    }

    public function test_demo_seeder_refuses_a_database_that_is_not_disposable(): void
    {
        $file = sys_get_temp_dir().'/not-disposable-'.uniqid().'.sqlite';
        touch($file);
        $default = config('database.default');

        try {
            config([
                'database.connections.demo_guard' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => ''],
                'database.default' => 'demo_guard',
            ]);

            (new AdminDemoSeeder)->run();
            $this->fail('The demo seeder must refuse.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('AdminDemoSeeder writes only to', $exception->getMessage());
            $this->assertStringContainsString('not to the file', $exception->getMessage());
            clearstatcache();
            $this->assertSame(0, filesize($file));
        } finally {
            config(['database.default' => $default]);
            DB::purge('demo_guard');
            unlink($file);
        }
    }

    public function test_demo_seeder_requires_an_administrator_and_leaves_accounts_alone(): void
    {
        $this->user(UserRole::MASTER);
        $this->assertDemoSeederRefuses('needs an existing administrator');

        $this->user(UserRole::ADMIN, 'owner@example.test');
        $accounts = DB::table('users')->orderBy('id')->get()->toArray();

        $this->seed(AdminDemoSeeder::class);

        $this->assertEquals($accounts, DB::table('users')->orderBy('id')->get()->toArray());
        $this->assertDatabaseCount('clients', 4);
    }

    public function test_command_creates_the_first_administrator_with_a_hashed_password(): void
    {
        // The surrounding spaces belong to the password.
        $password = ' '.Str::random(24).' ';

        $this->artisan('beauty:admin')
            ->expectsQuestion('Name', '  Synthetic Owner  ')
            ->expectsQuestion('E-mail', ' owner@example.test ')
            ->expectsQuestion(self::PASSWORD_PROMPT, $password)
            ->expectsQuestion('Confirm password', $password)
            ->assertSuccessful();

        $admin = User::query()->sole();
        $this->assertSame('Synthetic Owner', $admin->name);
        $this->assertSame('owner@example.test', $admin->email);
        $this->assertSame(UserRole::ADMIN, $admin->role);
        $this->assertNotSame($password, $admin->getRawOriginal('password'));
        $this->assertTrue(Hash::check($password, $admin->password));
    }

    public function test_command_rejects_weak_or_unconfirmed_passwords(): void
    {
        foreach ([Str::random(11), Str::random(73), str_repeat('я', 37)] as $password) {
            $this->artisan('beauty:admin')
                ->expectsQuestion('Name', 'Synthetic Owner')
                ->expectsQuestion('E-mail', 'owner@example.test')
                ->expectsQuestion(self::PASSWORD_PROMPT, $password)
                ->assertFailed();
        }

        $this->artisan('beauty:admin')
            ->expectsQuestion('Name', 'Synthetic Owner')
            ->expectsQuestion('E-mail', 'owner@example.test')
            ->expectsQuestion(self::PASSWORD_PROMPT, Str::random(24))
            ->expectsQuestion('Confirm password', Str::random(24))
            ->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_command_never_overwrites_or_promotes_an_account(): void
    {
        $master = $this->user(UserRole::MASTER, 'taken@example.test');
        $before = $master->refresh()->getRawOriginal();

        $this->artisan('beauty:admin')
            ->expectsQuestion('Name', 'Synthetic Owner')
            ->expectsQuestion('E-mail', 'Taken@example.test')
            ->assertFailed();

        $this->assertSame($before, $master->refresh()->getRawOriginal());
        $this->assertSame(1, User::query()->count());

        $this->user(UserRole::ADMIN, 'owner@example.test');

        // No prompts at all once an administrator exists.
        $this->artisan('beauty:admin')->assertFailed();
        $this->assertSame(2, User::query()->count());
    }

    public function test_command_finds_an_uppercase_duplicate_email(): void
    {
        $master = $this->user(UserRole::MASTER, 'INFO@example.test');
        $before = $master->refresh()->getRawOriginal();

        $this->artisan('beauty:admin')
            ->expectsQuestion('Name', 'Synthetic Owner')
            ->expectsQuestion('E-mail', 'info@example.test')
            ->expectsOutputToContain('already used by another account')
            ->assertFailed()
            ->run();

        $this->assertSame($before, $master->refresh()->getRawOriginal());
        $this->assertSame(1, User::query()->count());
    }

    public function test_command_refuses_to_run_noninteractively(): void
    {
        $this->artisan('beauty:admin', ['--no-interaction' => true])->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_command_refuses_without_a_terminal_even_in_testing(): void
    {
        $this->terminal = false;

        // No question is expected, so any prompt fails the test.
        $this->artisan('beauty:admin')
            ->expectsOutputToContain('interactive terminal')
            ->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_command_fails_closed_when_input_cannot_be_hidden(): void
    {
        $this->beforeHiddenAnswer = function (): void {
            throw new MissingInputException('Synthetic failure.');
        };

        $this->artisan('beauty:admin')
            ->expectsQuestion('Name', 'Synthetic Owner')
            ->expectsQuestion('E-mail', 'owner@example.test')
            ->expectsOutputToContain('Could not read the input')
            ->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_command_accepts_passwords_at_both_limits(): void
    {
        $passwords = [Str::random(12), str_repeat('я', 12), Str::random(72), str_repeat('я', 36)];

        foreach ($passwords as $password) {
            $this->attempt($password, $password)->assertSuccessful()->run();

            $this->assertTrue(Hash::check($password, User::query()->sole()->password));
            User::query()->delete();
        }
    }

    public function test_command_rejects_unusable_passwords(): void
    {
        $passwords = [
            str_repeat('я', 11),
            str_repeat(' ', 12),
            str_repeat("\t", 12),
            str_repeat("\u{00A0}", 12),
            "abcdefgh\0ijklm",
            "\xC3\x28".str_repeat('a', 12),
        ];

        foreach ($passwords as $password) {
            $this->attempt($password)->assertFailed()->run();
        }

        $password = Str::random(24);
        $this->attempt($password, $password.' ')->assertFailed()->run();

        $this->assertSame(0, User::query()->count());
    }

    public function test_command_hashes_a_password_that_looks_like_a_hash(): void
    {
        $password = password_hash('synthetic', PASSWORD_BCRYPT, ['cost' => 4]);

        $this->attempt($password, $password)->assertSuccessful()->run();

        $admin = User::query()->sole();
        $this->assertNotSame($password, $admin->getRawOriginal('password'));
        $this->assertTrue(Hash::check($password, $admin->password));
    }

    public function test_command_rejects_a_non_ascii_email(): void
    {
        $this->artisan('beauty:admin')
            ->expectsQuestion('Name', 'Synthetic Owner')
            ->expectsQuestion('E-mail', 'ówner@example.test')
            ->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_command_fails_closed_on_a_duplicate_mutex_row_without_showing_sql(): void
    {
        DB::table('cache_locks')->insert(['key' => CreateFirstAdmin::MUTEX_KEY, 'owner' => 'other', 'expiration' => 0]);
        $password = Str::random(24);

        $this->attempt($password, $password)
            ->expectsOutputToContain('The database operation failed')
            ->doesntExpectOutputToContain('SQLSTATE')
            ->doesntExpectOutputToContain('$2y$')
            ->assertFailed()
            ->run();

        $this->assertSame(0, User::query()->count());
    }

    public function test_command_fails_closed_while_another_connection_holds_the_mutex(): void
    {
        $this->onFileDatabase(function (string $file): void {
            $password = Str::random(24);
            $holder = new PDO('sqlite:'.$file);
            $holder->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $holder->beginTransaction();
            $holder->prepare('INSERT INTO cache_locks ("key", owner, expiration) VALUES (?, ?, ?)')
                ->execute([CreateFirstAdmin::MUTEX_KEY, 'other', 0]);

            try {
                $this->attempt($password, $password)
                    ->expectsOutputToContain('The database operation failed')
                    ->assertFailed()
                    ->run();
                $this->assertSame(0, User::query()->count());
            } finally {
                $holder->rollBack();
                $holder = null;
            }

            $this->attempt($password, $password)->assertSuccessful()->run();
            $this->artisan('beauty:admin')->assertFailed()->run();

            $this->assertSame(1, User::query()->count());
            $this->assertSame(0, DB::table('cache_locks')->count());
        });
    }

    public function test_command_rechecks_for_an_administrator_created_during_the_prompts(): void
    {
        $this->onFileDatabase(function (): void {
            $this->beforeHiddenAnswer = function (string $prompt): void {
                if ($prompt === 'Confirm password') {
                    User::on('competitor')->create([
                        'name' => 'Synthetic Competitor',
                        'email' => 'competitor@example.test',
                        'password' => Str::random(40),
                        'role' => UserRole::ADMIN,
                    ]);
                }
            };
            $password = Str::random(24);

            $this->attempt($password, $password)
                ->expectsOutputToContain('appeared meanwhile')
                ->assertFailed()
                ->run();

            $this->assertSame('competitor@example.test', User::query()->sole()->email);
            $this->assertSame(0, DB::table('cache_locks')->count());
        });
    }

    public function test_command_fails_closed_when_the_user_insert_fails(): void
    {
        $this->onFileDatabase(function (): void {
            DB::unprepared("CREATE TRIGGER fail_user_insert BEFORE INSERT ON users
                BEGIN SELECT RAISE(ABORT, 'synthetic insert failure'); END");
            $password = Str::random(24);

            $this->attempt($password, $password)
                ->expectsOutputToContain('The database operation failed')
                ->doesntExpectOutputToContain('SQLSTATE')
                ->doesntExpectOutputToContain('synthetic insert failure')
                ->doesntExpectOutputToContain('insert into')
                ->doesntExpectOutputToContain('$2y$')
                ->assertFailed()
                ->run();

            $this->assertSame(0, User::query()->count());
            $this->assertSame(0, DB::table('cache_locks')->count());
        });
    }

    public function test_command_rejects_invalid_or_control_characters_in_the_name(): void
    {
        $names = ["\xC3\x28", "\0Owner", "Owner\0", "\tOwner", "Own\x1Ber", "Owner\x7F", "Own\u{0085}er"];

        foreach ($names as $name) {
            // No further question is expected, so any later prompt fails the test.
            $this->artisan('beauty:admin')
                ->expectsQuestion('Name', $name)
                ->expectsOutputToContain('invalid or control characters')
                ->assertFailed()
                ->run();
        }

        $this->assertSame(0, User::query()->count());
    }

    public function test_command_checks_the_name_as_typed_before_any_trimming(): void
    {
        // A real input stream: mocked questions would not show whether Symfony trims the answer.
        foreach (["\0Owner", "Owner\0", "Owner\t"] as $name) {
            $command = $this->app->make(CreateFirstAdmin::class);
            $command->setLaravel($this->app);
            $tester = new CommandTester($command);
            $tester->setInputs([$name]);

            $this->assertSame(1, $tester->execute([], ['interactive' => true]));
            $this->assertStringContainsString('invalid or control characters', $tester->getDisplay());
        }

        $this->assertSame(0, User::query()->count());
    }

    public function test_command_accepts_international_names(): void
    {
        $names = ['Zoë Łukasiewicz-O’Brien', 'Анна Мария', '李小龙', "علی\u{200C}رضا"];

        foreach ($names as $name) {
            $password = Str::random(24);

            $this->artisan('beauty:admin')
                ->expectsQuestion('Name', "  {$name}  ")
                ->expectsQuestion('E-mail', 'owner@example.test')
                ->expectsQuestion(self::PASSWORD_PROMPT, $password)
                ->expectsQuestion('Confirm password', $password)
                ->assertSuccessful()
                ->run();

            $this->assertSame($name, User::query()->sole()->name);
            User::query()->delete();
        }
    }

    /** Answers the prompts; without a confirmation the command must stop at the password. */
    private function attempt(string $password, ?string $confirmation = null): \Illuminate\Testing\PendingCommand
    {
        $command = $this->artisan('beauty:admin')
            ->expectsQuestion('Name', 'Synthetic Owner')
            ->expectsQuestion('E-mail', 'owner@example.test')
            ->expectsQuestion(self::PASSWORD_PROMPT, $password);

        return $confirmation === null ? $command : $command->expectsQuestion('Confirm password', $confirmation);
    }

    /** Runs the test on a new temporary SQLite file that two independent connections can open. */
    private function onFileDatabase(Closure $test): void
    {
        $file = tempnam(sys_get_temp_dir(), 'first-admin-');
        $default = config('database.default');
        $connection = ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'busy_timeout' => 50];

        try {
            config([
                'database.connections.first_admin' => $connection,
                'database.connections.competitor' => $connection,
                'database.default' => 'first_admin',
            ]);
            Artisan::call('migrate', ['--database' => 'first_admin', '--force' => true]);

            $test($file);
        } finally {
            config(['database.default' => $default]);
            DB::purge('first_admin');
            DB::purge('competitor');
            unlink($file);
        }
    }

    private function user(UserRole $role, ?string $email = null): User
    {
        return User::query()->create([
            'name' => 'Synthetic User',
            'email' => $email ?? Str::random(12).'@example.test',
            'password' => Str::random(40),
            'role' => $role,
        ]);
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $tables = ['users', 'clients', 'services', 'devices', 'package_templates', 'client_packages',
            'visits', 'package_redemptions', 'payments', 'expenses'];

        return array_combine($tables, array_map(static fn (string $table): int => DB::table($table)->count(), $tables));
    }

    private function assertDemoSeederRefuses(string $reason): void
    {
        $before = $this->counts();

        try {
            (new AdminDemoSeeder)->run();
            $this->fail('The demo seeder must refuse.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('AdminDemoSeeder', $exception->getMessage());
            $this->assertStringContainsString($reason, $exception->getMessage());
        }

        $this->assertSame($before, $this->counts());
    }
}
