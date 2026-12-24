<?php

namespace App\Models;

use App\Enums\UserRole;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected static function booted(): void
    {
        static::creating(function (User $user): void {
            // The account role and eligibility to perform visits are separate.
            $user->is_bookable ??= $user->role === UserRole::MASTER;
            $user->all_services ??= true;
            $user->booking_version ??= 1;
            $user->schedule_version ??= 1;
        });
    }

    /** @return list<int> */
    public function qualifiedServiceIds(): array
    {
        return array_map('intval', $this->qualified_service_ids ?? []);
    }

    public function canPerformService(int $serviceId): bool
    {
        return $this->is_bookable && ($this->all_services || in_array($serviceId, $this->qualifiedServiceIds(), true));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_bookable' => 'bool',
            'all_services' => 'bool',
            'qualified_service_ids' => 'array',
            'booking_version' => 'int',
            'weekly_schedule' => 'array',
            'schedule_exceptions' => 'array',
            'schedule_version' => 'int',
        ];
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class, 'master_id');
    }
}
