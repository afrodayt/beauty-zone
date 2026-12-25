<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\VisitStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Visit extends Model
{
    use HasFactory;
    use SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'client_id',
        'service_id',
        'duration_minutes',
        'device_id',
        'master_id',
        'client_package_id',
        'zone',
        'starts_at',
        'price',
        'payment_method',
        'visit_status',
        'master_comment',
        'deduct_from_package',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'duration_minutes' => 'int',
            'starts_at' => 'datetime',
            'price' => 'decimal:2',
            'payment_method' => PaymentMethod::class,
            'visit_status' => VisitStatus::class,
            'deduct_from_package' => 'bool',
        ];
    }

    /**
     * End of the visit (not included in it), from the duration it was booked with.
     */
    public function endsAt(): CarbonImmutable
    {
        return $this->starts_at->toImmutable()->addMinutes($this->duration_minutes);
    }

    /** Settled by a package: shown in the accrued value, never charged to the client's balance. */
    public const COVERED_SQL = 'EXISTS (SELECT 1 FROM package_redemptions
        WHERE package_redemptions.visit_id = visits.id AND package_redemptions.covers_charge = 1)';

    /**
     * Everything an edit form shows and the deduction in force. A form opened before another edit has another value.
     */
    public function revision(): string
    {
        return hash('sha256', json_encode([
            $this->id, $this->client_id, $this->service_id, $this->duration_minutes, $this->device_id, $this->master_id,
            $this->client_package_id, $this->zone, $this->starts_at?->toIso8601String(), number_format((float) $this->price, 2, '.', ''),
            $this->payment_method->value, $this->visit_status->value, $this->master_comment, (bool) $this->deduct_from_package,
            $this->packageRedemption?->id, $this->packageRedemption?->covers_charge, (int) $this->package_changes,
        ], JSON_THROW_ON_ERROR));
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function master(): BelongsTo
    {
        return $this->belongsTo(User::class, 'master_id');
    }

    public function clientPackage(): BelongsTo
    {
        // An old visit keeps its package also after that package was deleted.
        return $this->belongsTo(ClientPackage::class)->withTrashed();
    }

    public function packageRedemption(): HasOne
    {
        return $this->hasOne(PackageRedemption::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }
}
