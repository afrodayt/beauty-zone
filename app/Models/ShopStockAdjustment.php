<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An applied manual stock change (App\Services\Shop\ProductStock). Written once, never changed.
 */
class ShopStockAdjustment extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'idempotency_key',
        'product_id',
        'operation',
        'quantity',
        'stock_before',
        'stock_after',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'product_id' => 'int',
            'quantity' => 'int',
            'stock_before' => 'int',
            'stock_after' => 'int',
        ];
    }
}
