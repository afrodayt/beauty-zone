<?php

namespace App\Enums;

enum InquiryStatus: string
{
    case NEW = 'NEW';
    case CONTACTED = 'CONTACTED';
    /** Set only together with the saved visit (App\Services\Admin\InquiryService::book), never by hand. */
    case BOOKED = 'BOOKED';
    case CLOSED = 'CLOSED';

    /**
     * Statuses an admin may set by hand.
     *
     * @return list<string>
     */
    public static function manual(): array
    {
        return [self::CONTACTED->value, self::CLOSED->value];
    }
}
