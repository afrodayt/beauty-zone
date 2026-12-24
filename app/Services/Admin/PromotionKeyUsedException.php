<?php

namespace App\Services\Admin;

use RuntimeException;

/**
 * The idempotency key already created a promotion from other data. Nothing was saved.
 */
final class PromotionKeyUsedException extends RuntimeException {}
