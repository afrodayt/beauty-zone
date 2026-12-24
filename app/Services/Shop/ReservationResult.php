<?php

namespace App\Services\Shop;

use App\Models\ShopReservation;

final class ReservationResult
{
    public function __construct(
        public readonly ShopReservation $reservation,
        // True when the same attempt had already been saved and nothing new was written.
        public readonly bool $replayed,
    ) {}
}
