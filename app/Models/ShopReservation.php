<?php

namespace App\Models;

use App\Enums\ShopReservationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pickup request for one product. PENDING until an admin confirms it; the status changes only
 * through App\Services\Shop\ReservationWorkflow.
 */
class ShopReservation extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'idempotency_key',
        'request_hash',
        'product_id',
        'product_title',
        'price_cents',
        'quantity',
        'name',
        'phone',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => ShopReservationStatus::PENDING->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'product_id' => 'int',
            'price_cents' => 'int',
            'quantity' => 'int',
            'lock_version' => 'int',
            'status' => ShopReservationStatus::class,
            'pickup_until' => 'date:Y-m-d',
            'confirmed_at' => 'datetime',
            'handed_over_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ShopProduct, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(ShopProduct::class, 'product_id');
    }
}
