<?php

namespace App\Services\Shop;

use App\Models\ShopProduct;
use App\Models\ShopStockAdjustment;

final class StockAdjustmentResult
{
    public function __construct(
        public readonly ShopProduct $product,
        public readonly ShopStockAdjustment $adjustment,
        // True when this change had already been applied earlier and nothing was written now.
        public readonly bool $replayed,
    ) {}
}
