<?php

namespace App\Services\Admin;

use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The original key/hash survive edits and soft deletion, so a delayed retry cannot create a new entry. */
final class LedgerIntent
{
    public static function create(string $model, string $key, array $attributes, ?callable $validate = null): Model
    {
        ksort($attributes);
        $hash = hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));

        // Check before starting the write transaction. A consistent SELECT inside it establishes a
        // stale snapshot in MariaDB, so later locking reads/inserts can get ER_CHECKREAD (1020).
        $existing = $model::withTrashed()->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            return self::replay($existing, $hash);
        }

        try {
            return DB::transaction(function () use ($model, $key, $hash, $attributes, $validate): Model {
                // Values the server derives itself are saved, but are not part of the intent that a retry repeats.
                $derived = $validate !== null ? $validate() : null;

                $entry = new $model([...$attributes, ...($derived ?? [])]);
                $entry->forceFill(['idempotency_key' => $key, 'request_hash' => $hash]);
                if (! $entry->save()) {
                    throw new \RuntimeException('Ledger entry was not saved.');
                }

                return $entry;
            }, 3);
        } catch (Throwable $exception) {
            // MariaDB snapshot isolation can report 1020 rather than a unique-key violation when
            // a competing insert just committed. Only look for a replay after our transaction unwound.
            if (DB::transactionLevel() !== 0 || (! $exception instanceof UniqueConstraintViolationException
                && ! app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($exception))) {
                throw $exception;
            }

            $existing = $model::withTrashed()->where('idempotency_key', $key)->first();
            if ($existing === null) {
                throw $exception;
            }

            return self::replay($existing, $hash);
        }
    }

    private static function replay(Model $entry, string $hash): Model
    {
        abort_if($entry->request_hash !== $hash || $entry->trashed(), 409, 'Эта операция уже использована или отменена. Уточните её результат перед новой записью.');

        return $entry;
    }
}
