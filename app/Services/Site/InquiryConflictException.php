<?php

namespace App\Services\Site;

use RuntimeException;

/**
 * The idempotency key belongs to a saved request with different data. Nothing was saved.
 */
final class InquiryConflictException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The idempotency key was already used for a different request.');
    }
}
