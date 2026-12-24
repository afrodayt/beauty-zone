<?php

namespace App\Services\Admin;

use App\Models\Client;

class ClientPhone
{
    /** No inference of country codes or extensions: compare unambiguous formatting only. */
    public static function key(string $phone): ?string
    {
        $phone = trim($phone);
        if (! preg_match('/\A[+0-9\s().-]+\z/u', $phone)) {
            return null;
        }

        if (str_starts_with($phone, '+') || str_starts_with($phone, '00')) {
            $phone = preg_replace('/\(\s*0\s*\)/u', '', $phone);
        }
        $phone = preg_replace('/[^0-9+]/u', '', $phone);
        if (str_starts_with($phone, '00')) {
            $phone = '+'.substr($phone, 2);
        }

        return preg_match('/\A\+?[0-9]{6,20}\z/', $phone) ? $phone : null;
    }

    /** @return array{active: int, archived: int, total: int} */
    public function matches(string $phone, ?int $excludeId = null): array
    {
        $key = self::key($phone);
        if ($key === null) {
            return ['active' => 0, 'archived' => 0, 'total' => 0];
        }

        // Narrow by last digits in order; normalize candidate numbers without rewriting the stored phone.
        $matches = Client::withTrashed()
            ->when($excludeId !== null, static fn ($query) => $query->whereKeyNot($excludeId))
            ->where('phone', 'like', '%'.implode('%', str_split(substr($key, -6))).'%')
            ->get(['id', 'phone', 'deleted_at'])
            ->filter(static fn (Client $client): bool => self::key($client->phone) === $key);

        $archived = $matches->filter(static fn (Client $client): bool => $client->trashed())->count();

        return ['active' => $matches->count() - $archived, 'archived' => $archived, 'total' => $matches->count()];
    }
}
