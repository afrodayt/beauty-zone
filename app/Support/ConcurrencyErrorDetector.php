<?php

namespace App\Support;

use Illuminate\Database\ConcurrencyErrorDetector as LaravelConcurrencyErrorDetector;
use PDOException;
use Throwable;

/**
 * Adds MariaDB error 1020 (ER_CHECKREAD, "Record has changed since last read ...; try restarting transaction")
 * to the errors after which Laravel restarts a transaction.
 *
 * With innodb_snapshot_isolation=ON (default since MariaDB 11.6) a locking read of a row changed after the
 * snapshot fails with it, and the server rolls the whole transaction back, savepoints included. Laravel does
 * not know the code, so in a nested transaction it tried to return to a savepoint that no longer existed and
 * hid the cause behind error 1305. Recognised, it is treated as a deadlock: DB::transaction() with attempts
 * left starts again; a nested one passes DeadlockException to the owner of the outer transaction, who alone
 * can restart it. It must not be swallowed there: nothing written before it in that transaction exists.
 */
class ConcurrencyErrorDetector extends LaravelConcurrencyErrorDetector
{
    private const ER_CHECKREAD = 1020;

    public function causedByConcurrencyError(Throwable $e): bool
    {
        // DeadlockException keeps the original error only as its previous exception.
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException
                && ($cause->errorInfo[0] ?? null) === 'HY000'
                && (int) ($cause->errorInfo[1] ?? 0) === self::ER_CHECKREAD) {
                return true;
            }
        }

        return parent::causedByConcurrencyError($e);
    }
}
