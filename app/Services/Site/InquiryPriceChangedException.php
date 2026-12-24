<?php

namespace App\Services\Site;

use RuntimeException;

/**
 * The price item costs something else than the amount the visitor confirmed, or it was renamed.
 * Nothing was saved.
 */
final class InquiryPriceChangedException extends RuntimeException
{
    /**
     * @param  array{id: string, service_id: string, label: string, price_cents: int, regular_price_cents: int, promotion_ends_on: ?string, hidden: bool}  $price
     */
    public function __construct(public readonly array $price, public readonly bool $labelChanged = false)
    {
        parent::__construct('The price of the selected item has changed.');
    }
}
