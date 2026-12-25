<?php

namespace App\Models;

use App\Enums\PackageStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class ClientPackage extends Model
{
    use HasFactory;
    use SoftDeletes;

    /** Only a warning in the admin; the package works until expires_at. */
    public const EXPIRES_SOON_DAYS = 14;

    public const STATE_EXPIRES_SOON = 'EXPIRES_SOON';

    /** Only a list filter: paymentState() is UNPAID, some procedures are used and the package is not canceled. */
    public const STATE_USED_UNPAID = 'USED_UNPAID';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'client_id',
        'package_template_id',
        'service_id',
        'name',
        'total_procedures',
        'remaining_procedures',
        'purchased_amount',
        'purchased_on',
        'validity_days',
        'expires_at',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_procedures' => 'int',
            'remaining_procedures' => 'int',
            'purchased_amount' => 'decimal:2',
            'purchased_on' => 'date:Y-m-d',
            'validity_days' => 'int',
            'expires_at' => 'datetime',
            'status' => PackageStatus::class,
        ];
    }

    /**
     * The status as it is now: nothing rewrites a stored ACTIVE when the term ends.
     */
    public function currentStatus(): PackageStatus
    {
        return match (true) {
            $this->status !== PackageStatus::ACTIVE => $this->status,
            $this->remaining_procedures <= 0 => PackageStatus::EXHAUSTED,
            $this->expires_at !== null && $this->expires_at->isPast() => PackageStatus::EXPIRED,
            default => PackageStatus::ACTIVE,
        };
    }

    public function expiresSoon(): bool
    {
        return $this->currentStatus() === PackageStatus::ACTIVE
            && $this->expires_at !== null
            && $this->expires_at->lte(now()->addDays(self::EXPIRES_SOON_DAYS));
    }

    /**
     * The same rules as currentStatus(), expiresSoon() and paymentState(), for lists.
     */
    public function scopeInState(Builder $query, string $state): void
    {
        $now = now();
        $active = PackageStatus::ACTIVE->value;

        match ($state) {
            PackageStatus::ACTIVE->value => $query->where('status', $active)->where('remaining_procedures', '>', 0)
                ->where(static fn (Builder $term) => $term->whereNull('expires_at')->orWhere('expires_at', '>=', $now)),
            self::STATE_EXPIRES_SOON => $query->where('status', $active)->where('remaining_procedures', '>', 0)
                ->whereBetween('expires_at', [$now, $now->copy()->addDays(self::EXPIRES_SOON_DAYS)]),
            self::STATE_USED_UNPAID => $query->where('status', '!=', PackageStatus::CANCELED->value)
                ->whereNotNull('purchased_on')->where('purchased_amount', '>', 0)->whereDoesntHave('payment')
                ->whereColumn('remaining_procedures', '<', 'total_procedures'),
            PackageStatus::EXPIRED->value => $query->where(static fn (Builder $any) => $any->where('status', $state)
                ->orWhere(static fn (Builder $late) => $late->where('status', $active)
                    ->where('remaining_procedures', '>', 0)->where('expires_at', '<', $now))),
            PackageStatus::EXHAUSTED->value => $query->where(static fn (Builder $any) => $any->where('status', $state)
                ->orWhere(static fn (Builder $empty) => $empty->where('status', $active)->where('remaining_procedures', '<=', 0))),
            default => $query->where('status', $state),
        };
    }

    /**
     * A package pays for one service. Packages sold before this rule may have none and go on as they were sold.
     */
    public function covers(int $serviceId): bool
    {
        $own = $this->service_id ?? $this->template?->service_id;

        return $own === null || $own === $serviceId;
    }

    public function scopeForService(Builder $query, int $serviceId): void
    {
        $query->where(static fn (Builder $any) => $any->where('service_id', $serviceId)
            ->orWhere(static fn (Builder $old) => $old->whereNull('service_id')
                ->whereDoesntHave('template', static fn (Builder $template) => $template
                    ->whereNotNull('service_id')->where('service_id', '!=', $serviceId))));
    }

    /**
     * LEGACY: sold before payments were linked to packages, nothing is known and nothing is guessed.
     */
    public function paymentState(): string
    {
        return match (true) {
            $this->purchased_on === null => 'LEGACY',
            $this->payment !== null => 'PAID',
            (float) $this->purchased_amount === 0.0 => 'FREE',
            default => 'UNPAID',
        };
    }

    /** Includes the balance, so an edit never overwrites a deduction made meanwhile. */
    public function revision(): string
    {
        return hash('sha256', json_encode([
            $this->id, $this->client_id, $this->total_procedures, $this->remaining_procedures,
            $this->expires_at?->toIso8601String(), $this->status->value,
        ], JSON_THROW_ON_ERROR));
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(PackageTemplate::class, 'package_template_id')->withTrashed();
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class)->withTrashed();
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    public function operations(): HasMany
    {
        return $this->hasMany(PackageOperation::class);
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(PackageRedemption::class);
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class);
    }
}
