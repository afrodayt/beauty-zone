<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * History of a sold package. A row is written once, in the transaction of the change it describes.
 */
class PackageOperation extends Model
{
    public const DEDUCTED = 'DEDUCTED';

    public const RETURNED = 'RETURNED';

    public const CANCELED = 'CANCELED';

    public const REOPENED = 'REOPENED';

    public const TERM_CHANGED = 'TERM_CHANGED';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(static fn () => throw new LogicException('Package history is append-only.'));
        static::deleting(static fn () => throw new LogicException('Package history is append-only.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['procedures' => 'int', 'remaining_after' => 'int', 'visit_starts_at' => 'datetime', 'deducted_at' => 'datetime'];
    }

    /**
     * Call after the package has been saved: its balance is copied as the result.
     */
    public static function record(
        ClientPackage $package,
        string $type,
        ?string $note = null,
        ?PackageRedemption $redemption = null,
        ?string $serviceName = null
    ): void {
        $user = auth()->user();

        static::query()->create([
            'client_package_id' => $package->id,
            'type' => $type,
            'procedures' => match ($type) {
                self::DEDUCTED => -$redemption->procedures_deducted,
                self::RETURNED => $redemption->procedures_deducted,
                default => 0,
            },
            'remaining_after' => $package->remaining_procedures,
            'visit_id' => $redemption?->visit_id,
            'package_redemption_id' => $redemption?->id,
            'visit_starts_at' => $redemption?->redeemed_at,
            'deducted_at' => $type === self::RETURNED ? $redemption->created_at : null,
            'service_name' => $serviceName,
            'note' => $note,
            'user_id' => $user?->id,
            'user_name' => $user?->name,
        ]);
    }
}
