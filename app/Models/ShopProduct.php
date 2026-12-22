<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A cosmetics product of the showcase (/kozmetika). Hidden rather than deleted: reservations refer to it.
 *
 * stock_quantity and held_quantity change only through App\Services\Shop (conditional updates), so
 * held_quantity is deliberately not fillable.
 */
class ShopProduct extends Model
{
    public const TITLE_MAX = 150;

    public const DESCRIPTION_MAX = 2000;

    public const STOCK_MAX = 99_999;

    // Private disk: a photo is served only by ShopController::photo().
    public const PHOTO_DISK = 'local';

    public const PHOTO_DIRECTORY = 'shop-products';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'title',
        'description',
        'price_cents',
        'stock_quantity',
        'is_published',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'stock_quantity' => 0,
        'held_quantity' => 0,
        'is_published' => false,
        'lock_version' => 1,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_cents' => 'int',
            'stock_quantity' => 'int',
            'held_quantity' => 'int',
            'is_published' => 'bool',
            'lock_version' => 'int',
        ];
    }

    /**
     * @return HasMany<ShopReservation, $this>
     */
    public function reservations(): HasMany
    {
        return $this->hasMany(ShopReservation::class, 'product_id');
    }

    /**
     * Units that can still be promised: physical stock minus confirmed reservations.
     */
    public function availableQuantity(): int
    {
        return max(0, $this->stock_quantity - $this->held_quantity);
    }

    /**
     * The random file name: every uploaded photo gets a new one, so it identifies the photo.
     */
    public function photoId(): ?string
    {
        return $this->photo_path === null ? null : basename($this->photo_path);
    }

    public function photoUrl(): ?string
    {
        return $this->photo_path === null
            ? null
            : route('site.shop.photo', ['product' => $this->id, 'file' => $this->photoId()], absolute: false);
    }
}
