<?php

namespace App\Enums;

enum ClientAcquisitionSource: string
{
    case WEBSITE = 'website';
    case GOOGLE_MAPS = 'google_maps';
    case INSTAGRAM = 'instagram';
    case REFERRAL = 'referral';
    case PHONE = 'phone';
    case WALK_IN = 'walk_in';
    case OTHER = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
