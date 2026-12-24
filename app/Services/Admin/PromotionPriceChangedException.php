<?php

namespace App\Services\Admin;

use App\Models\SitePrice;
use App\Models\SitePromotion;
use RuntimeException;

/**
 * The item's regular price is not the one the admin saw while setting the discount. Nothing was saved.
 */
final class PromotionPriceChangedException extends RuntimeException
{
    public function __construct(public readonly SitePrice $price, public readonly ?SitePromotion $promotion = null)
    {
        parent::__construct('The regular price was changed in the meantime.');
    }
}
