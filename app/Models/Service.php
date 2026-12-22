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
     * How far back to look for visits that may still be going on.
     */
    public static function longestDurationMinutes(): int
    {
        return max(self::DEFAULT_DURATION_MINUTES, (int) self::withTrashed()->max('duration_minutes'));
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
