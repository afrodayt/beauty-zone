<?php

namespace App\Services\Shop;

use App\Models\ShopProduct;
use RuntimeException;

/**
 * The product costs something else than the visitor confirmed, or it was renamed. Nothing was saved.
 */
final class ProductChangedException extends RuntimeException
{
    public function __construct(public readonly ShopProduct $product, public readonly bool $titleChanged)
    {
        parent::__construct('The product has changed.');
    }
}
