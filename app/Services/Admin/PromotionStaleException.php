<?php

namespace App\Services\Admin;

use App\Models\SitePromotion;
use RuntimeException;

/**
 * The promotion was saved by someone else since the admin loaded it. Nothing was saved.
 */
final class PromotionStaleException extends RuntimeException
{
    public function __construct(public readonly SitePromotion $current)
    {
        parent::__construct('The promotion was changed in the meantime.');
    }
}
