<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PackageTemplate extends Model
{
    use HasFactory;
    use SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'service_id',
        'procedure_count',
        'price',
        'duration_days',
        'description',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'procedure_count' => 'int',
            'price' => 'decimal:2',
            'duration_days' => 'int',
            'is_active' => 'bool',
        ];
    }

    /** Detects an edit made from an outdated form. */
    public function revision(): string
    {
        return hash('sha256', json_encode([
            $this->id, $this->name, $this->service_id, $this->procedure_count, $this->price,
            $this->duration_days, $this->description, $this->is_active,
        ], JSON_THROW_ON_ERROR));
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class)->withTrashed();
    }

    public function clientPackages(): HasMany
    {
        return $this->hasMany(ClientPackage::class);
    }
}
