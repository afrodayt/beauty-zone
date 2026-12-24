<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Service extends Model
{
    use HasFactory;
    use SoftDeletes;

    /** Used when a service has no usable duration. */
    public const DEFAULT_DURATION_MINUTES = 60;

    /** The longest allowed service: overlap queries look back only this far. */
    public const MAX_DURATION_MINUTES = 600;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'code',
        'color',
        'duration_minutes',
        'base_price',
        'is_active',
        'required_device_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'duration_minutes' => 'int',
            'base_price' => 'decimal:2',
            'is_active' => 'bool',
            'required_device_id' => 'int',
        ];
    }

    /**
     * Revision of the fields editable in the operational catalog. Apparatus assignment is a separate
     * operation and must not invalidate an ordinary form, or silently refresh its revision.
     */
    public function operationalRevision(): string
    {
        return hash('sha256', json_encode([
            $this->id,
            $this->code,
            $this->name,
            $this->color,
            $this->duration_minutes,
            $this->base_price,
            $this->is_active,
            $this->trashed(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Duration a visit booked now gets.
     */
    public function bookingMinutes(): int
    {
        return $this->duration_minutes ?: self::DEFAULT_DURATION_MINUTES;
    }

    /**
     * The device every visit of this service occupies (null: the device is optional and chosen by hand).
     */
    public function requiredDevice(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'required_device_id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class);
    }

    public function packageTemplates(): HasMany
    {
        return $this->hasMany(PackageTemplate::class);
    }
}
