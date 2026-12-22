<?php

namespace App\Enums;

enum VisitStatus: string
{
    case SCHEDULED = 'SCHEDULED';
    case ARRIVED = 'ARRIVED';
    case CANCELED = 'CANCELED';
    case NO_SHOW = 'NO_SHOW';

    /**
     * Statuses that keep the master and the device busy; canceled and missed visits free the time.
     *
     * @return list<self>
     */
    public static function occupying(): array
    {
        return [self::SCHEDULED, self::ARRIVED];
    }

    public function occupiesTime(): bool
    {
        return in_array($this, self::occupying(), true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
