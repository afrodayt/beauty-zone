<?php

namespace App\Services\Admin;

use RuntimeException;
use Throwable;

/**
 * A save kept losing against concurrent saves of the same item and was given up. Nothing was saved.
 */
final class PromotionBusyException extends RuntimeException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct('The promotion could not be saved because of concurrent saves.', 0, $previous);
    }
}
