<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PDOException;
use RuntimeException;
use Symfony\Component\Console\Question\Question;
use TypeError;

/**
 * Creates the first administrator. Everything is typed at the prompts, so the password never reaches
 * the shell history or the process list. Existing accounts are never changed.
 */
class CreateFirstAdmin extends Command
{
    /** Row in cache_locks that serializes concurrent runs of this command on one database. */
    public const MUTEX_KEY = 'beauty:admin:first-administrator';

    private const MIN_PASSWORD_CHARACTERS = 12;

    /** bcrypt silently ignores everything past this many bytes. */
    private const MAX_PASSWORD_BYTES = 72;

    protected $signature = 'beauty:admin';

    protected $description = 'Interactively create the first administrator';

    public function handle(): int
    {
        try {
            return $this->createFirstAdmin();
        } catch (PDOException) {
            // Neither shown nor reported: the message carries the SQL and its bindings, password hash included.
            // No claim that nothing changed: a connection lost during commit leaves the outcome unknown.
            $this->error('The database operation failed. Check whether an administrator exists before trying again.');

            return self::FAILURE;
        }
    }

    protected function isTerminal(): bool
    {
        return defined('STDIN') && stream_isatty(STDIN);
    }

    /** The typed line without its line ending, with nothing else trimmed. */
    private function askRaw(string $prompt): string
    {
        $question = (new Question($prompt))->setTrimmable(false);

        return preg_replace('/\r?\n\z/', '', (string) $this->output->askQuestion($question));
    }

    protected function askHidden(string $prompt): string
    {
        // No fallback to visible input. No trimming: the login form does not trim passwords either.
        $question = (new Question($prompt))
            ->setHidden(true)
            ->setHiddenFallback(false)
            ->setTrimmable(false);

        return rtrim((string) $this->output->askQuestion($question), "\r\n");
    }

    private function createFirstAdmin(): int
    {
        // Piped input counts as noninteractive even without --no-interaction.
        if (! $this->input->isInteractive() || ! $this->isTerminal()) {
            return $this->refuse('This command works only in an interactive terminal.');
        }

        if ($this->adminExists()) {
            return $this->refuse('An administrator already exists.');
        }

        try {
            $rawName = $this->askRaw('Name');

            // Checked before trimming, which would silently drop NUL and some control characters.
            if (! mb_check_encoding($rawName, 'UTF-8') || preg_match('/\p{Cc}/u', $rawName)) {
                return $this->refuse('The name has invalid or control characters.');
            }

            $name = trim($rawName);
            $email = trim((string) $this->ask('E-mail'));

            $errors = Validator::make(
                ['name' => $name, 'email' => $email],
                ['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255']]
            )->errors();

            if ($errors->isNotEmpty()) {
                return $this->refuse($errors->first());
            }

            // Databases disagree on how to lowercase other characters, so duplicates could slip through.
            if (preg_match('/[^\x21-\x7E]/', $email)) {
                return $this->refuse('The e-mail may contain only ASCII characters without spaces.');
            }

            if ($this->emailTaken($email)) {
                return $this->refuse('This e-mail is already used by another account.');
            }

            $password = $this->askHidden('Password (at least '.self::MIN_PASSWORD_CHARACTERS.' characters)');

            if ($problem = $this->passwordProblem($password)) {
                return $this->refuse($problem);
            }

            if ($this->askHidden('Confirm password') !== $password) {
                return $this->refuse('The passwords do not match.');
            }
        } catch (PDOException $exception) {
            // It is a RuntimeException too, but not an input problem.
            throw $exception;
        } catch (RuntimeException|TypeError) {
            // Symfony throws either one when the terminal cannot hide the input or there is nothing to read.
            return $this->refuse('Could not read the input. Use a terminal that can hide what you type.');
        }

        // PostgreSQL accepts an isolation level only before the first query of an outermost transaction.
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            return $this->refuse('The database is already inside a transaction.');
        }

        // Hashed here because the model cast stores a value that already looks like a hash as it is.
        if (! $this->insertAdmin($name, $email, Hash::make($password))) {
            return $this->refuse('An administrator or an account with this e-mail appeared meanwhile.');
        }

        $this->info('The administrator has been created.');

        return self::SUCCESS;
    }

    /**
     * Checks again and inserts while holding a database mutex. The first statement writes a row with a
     * unique key: another run doing the same waits for this transaction or fails. The row is removed before
     * the commit and a rollback discards it, so nothing stays behind and there is no lifetime to expire.
     */
    private function insertAdmin(string $name, string $email, string $passwordHash): bool
    {
        return DB::transaction(function () use ($name, $email, $passwordHash): bool {
            // Under REPEATABLE READ the snapshot is taken before the wait for the mutex ends, so the checks
            // below would miss what the other run committed. Applies to this transaction only.
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            }

            DB::table('cache_locks')->insert([
                'key' => self::MUTEX_KEY,
                'owner' => Str::random(40),
                'expiration' => 0,
            ]);

            $free = ! $this->adminExists() && ! $this->emailTaken($email);

            if ($free) {
                User::query()->create([
                    'name' => $name,
                    'email' => $email,
                    'password' => $passwordHash,
                    'role' => UserRole::ADMIN,
                ]);
            }

            DB::table('cache_locks')->where('key', self::MUTEX_KEY)->delete();

            return $free;
        });
    }

    private function passwordProblem(string $password): ?string
    {
        return match (true) {
            // A console code page other than UTF-8 would save a password the login form can never match.
            ! mb_check_encoding($password, 'UTF-8'), str_contains($password, "\0") => 'The password has characters this terminal cannot pass on correctly.',
            preg_match('/^\s*$/u', $password) === 1 => 'The password cannot consist of spaces only.',
            mb_strlen($password, 'UTF-8') < self::MIN_PASSWORD_CHARACTERS => 'The password must be at least '.self::MIN_PASSWORD_CHARACTERS.' characters long.',
            strlen($password) > self::MAX_PASSWORD_BYTES => 'The password must be no longer than '.self::MAX_PASSWORD_BYTES.' bytes.',
            default => null,
        };
    }

    private function adminExists(): bool
    {
        return User::query()->where('role', UserRole::ADMIN->value)->exists();
    }

    /**
     * The new address is ASCII, so this covers exact and case-insensitive duplicates. Compared in PHP
     * because SQL LOWER() follows the database locale (a Turkish one turns "I" into a dotless "ı").
     * The users table holds staff only, so reading every address is cheap.
     */
    private function emailTaken(string $email): bool
    {
        $wanted = strtolower($email);

        foreach (User::query()->select('email')->toBase()->cursor() as $user) {
            if (strtolower($user->email) === $wanted) {
                return true;
            }
        }

        return false;
    }

    private function refuse(string $reason): int
    {
        $this->error($reason.' Nothing was changed.');

        return self::FAILURE;
    }
}
