<?php

namespace App\Models;

use App\Enums\ClientStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Client extends Model
{
    use HasFactory;
    use SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'full_name',
        'phone',
        'birth_date',
        'status',
        'notes',
        'contra_pregnancy',
        'contra_allergy',
        'contra_skin_damage',
        'contra_varicose',
        'last_visit_at',
        'cohort',
        'acquisition_source',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'status' => ClientStatus::class,
            'contra_pregnancy' => 'bool',
            'contra_allergy' => 'bool',
            'contra_skin_damage' => 'bool',
            'contra_varicose' => 'bool',
            'last_visit_at' => 'datetime',
        ];
    }

    /** Only editable profile fields, not the derived last visit/date or payment balance. */
    public function profileRevision(): string
    {
        return hash_hmac('sha256', json_encode([
            $this->id, $this->full_name, $this->phone, $this->birth_date?->toDateString(),
            $this->status?->value, $this->notes, $this->contra_pregnancy, $this->contra_allergy,
            $this->contra_skin_damage, $this->contra_varicose, $this->trashed(),
            $this->cohort, $this->acquisition_source,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function clientPackages(): HasMany
    {
        return $this->hasMany(ClientPackage::class);
    }
}
