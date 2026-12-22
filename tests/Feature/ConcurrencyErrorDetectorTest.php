<?php

namespace Tests\Feature;

use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\TestCase;

/**
 * How transactions react to MariaDB error 1020. The error is thrown by hand on SQLite in memory (phpunit.xml);
 * the real server is covered by VisitRaceTest.
 */
class ConcurrencyErrorDetectorTest extends TestCase
{
    public function test_a_transaction_with_attempts_left_starts_again(): void
    {
        $runs = 0;

        $result = DB::transaction(function () use (&$runs): string {
            if (++$runs === 1) {
                throw $this->error(1020);
            }

            return 'done';
        }, 3);

        $this->assertSame('done', $result);
        $this->assertSame(2, $runs);
    }

    public function test_a_nested_transaction_leaves_the_restart_to_the_outer_one(): void
    {
        $outer = 0;
        $inner = 0;

        DB::transaction(function () use (&$outer, &$inner): void {
            $outer++;
            DB::transaction(function () use (&$inner): void {
                if (++$inner === 1) {
                    throw $this->error(1020);
                }
            }, 3);
        }, 2);

        $this->assertSame([2, 2], [$outer, $inner]);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_without_attempts_the_original_error_reaches_the_caller(): void
    {
        try {
            DB::transaction(fn () => DB::transaction(fn () => throw $this->error(1020), 3));
            $this->fail('The error must reach the caller.');
        } catch (DeadlockException $exception) {
            $this->assertSame(1020, $exception->getPrevious()->errorInfo[1]);
        }

        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_other_errors_are_not_retried(): void
    {
        $runs = 0;

        try {
            DB::transaction(function () use (&$runs): never {
                $runs++;

                throw $this->error(1305);
            }, 3);
        } catch (PDOException) {
        }

        $this->assertSame(1, $runs);
    }

    private function error(int $code): PDOException
    {
        $exception = new PDOException("SQLSTATE[HY000]: General error: {$code}");
        $exception->errorInfo = ['HY000', $code, 'General error'];

        return $exception;
    }
}
