<?php

namespace App\Services\Shop;

use RuntimeException;

/**
 * An admin action that is not possible in the current state. Nothing was saved.
 */
final class ShopRefusedException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
