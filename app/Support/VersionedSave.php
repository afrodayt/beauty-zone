<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Optimistic save of a row that has a string primary key and a lock_version column.
 */
final class VersionedSave
{
    /**
     * Saves only if nobody else saved this row since the admin loaded it; null when somebody did.
     * Version 0 means that the row did not exist yet.
     *
     * Returns exactly the version written here. The row is read back in the transaction of its update,
     * while the update still locks it: read later, it could already hold another admin's save, which
     * the editor would then take for its own.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @param  array<string, mixed>  $values
     * @return T|null
     */
    public static function save(string $model, string $key, int $lockVersion, array $values): ?Model
    {
        try {
            return DB::transaction(function () use ($model, $key, $lockVersion, $values): ?Model {
                if ($lockVersion === 0) {
                    return $model::query()->create([(new $model)->getKeyName() => $key, ...$values]);
                }

                $updated = $model::query()
                    ->whereKey($key)
                    ->where('lock_version', $lockVersion)
                    ->increment('lock_version', 1, $values);

                return $updated > 0 ? $model::query()->findOrFail($key) : null;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Two first saves at once: the other one created the row.
            return null;
        }
    }
}
