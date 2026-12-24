<?php

namespace App\Enums;

enum ClientCohort: string
{
    case LEGACY_PARTNER = 'legacy_partner';
    case NEW_SALON = 'new_salon';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
