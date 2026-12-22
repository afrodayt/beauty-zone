<?php

namespace App\Enums;

/**
 * PENDING → CONFIRMED → HANDED_OVER; PENDING and CONFIRMED can be CANCELLED.
 * Only a CONFIRMED reservation holds stock. HANDED_OVER and CANCELLED are final.
 */
enum ShopReservationStatus: string
{
    case PENDING = 'PENDING';
    case CONFIRMED = 'CONFIRMED';
    case HANDED_OVER = 'HANDED_OVER';
    case CANCELLED = 'CANCELLED';

    /**
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::PENDING => [self::CONFIRMED, self::CANCELLED],
            self::CONFIRMED => [self::HANDED_OVER, self::CANCELLED],
            self::HANDED_OVER, self::CANCELLED => [],
        };
    }

    public function canBecome(self $status): bool
    {
        return in_array($status, $this->next(), true);
    }
}
