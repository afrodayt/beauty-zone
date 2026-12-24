<?php

namespace App\Services\Shop;

use RuntimeException;

/**
 * The idempotency key belongs to a saved request with different data. Nothing was saved.
 */
final class ReservationConflictException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The idempotency key was already used for a different request.');
    }
}
