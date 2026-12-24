<?php

namespace App\Services\Site;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * The period of a promotion, given as salon-local dates with both days included.
 *
 * It starts at 00:00 of the first day and ends at the midnight after the last day, exclusive
 * (the last moment shown to people is 23:59:59), always in the salon's time zone. On the days the
 * clocks change such a day lasts 23 or 25 hours; midnight itself always exists in Europe/Bratislava.
 */
final class PromotionPeriod
{
    public const TIMEZONE = 'Europe/Bratislava';

    public const SCHEDULED = 'scheduled';

    public const ACTIVE = 'active';

    public const ENDED = 'ended';

    private function __construct(
        public readonly string $startsOn,
        public readonly string $endsOn,
        public readonly CarbonImmutable $startsAt,
        public readonly CarbonImmutable $endsBefore,
    ) {}

    /**
     * @param  string  $startsOn  first day, Y-m-d
     * @param  string  $endsOn  last day, Y-m-d, not before the first one
     */
    public static function fromDates(string $startsOn, string $endsOn): self
    {
        $start = self::localDay($startsOn);
        $end = self::localDay($endsOn);

        if ($end->lessThan($start)) {
            throw new InvalidArgumentException('A promotion cannot end before it starts.');
        }

        return new self($startsOn, $endsOn, $start, $end->addDay()->startOfDay());
    }

    /**
     * The salon-local date at the given moment (Y-m-d).
     */
    public static function localDate(CarbonInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone(self::TIMEZONE)->toDateString();
    }

    /**
     * The next salon-local midnight after the given moment. Promotions start and end only at local midnight,
     * so a price computed at $at stays valid until then at most: nothing that keeps a computed price
     * (a cache, a page) may keep it longer, or a finished promotion would still be shown.
     */
    public static function nextBoundaryAfter(CarbonInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone(self::TIMEZONE)->addDay()->startOfDay();
    }

    public function stateAt(CarbonInterface $at): string
    {
        if ($at->lessThan($this->startsAt)) {
            return self::SCHEDULED;
        }

        return $at->lessThan($this->endsBefore) ? self::ACTIVE : self::ENDED;
    }

    public function contains(CarbonInterface $at): bool
    {
        return $this->stateAt($at) === self::ACTIVE;
    }

    private static function localDay(string $date): CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new InvalidArgumentException("Invalid promotion date \"{$date}\".");
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TIMEZONE);
        if ($day === null || $day->toDateString() !== $date) {
            throw new InvalidArgumentException("Invalid promotion date \"{$date}\".");
        }

        return $day->startOfDay();
    }
}
