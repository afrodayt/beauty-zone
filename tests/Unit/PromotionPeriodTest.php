<?php

namespace Tests\Unit;

use App\Services\Site\PromotionPeriod;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Promotion periods: salon-local whole days, the end is the midnight after the last day (exclusive).
 * Europe/Bratislava switches to summer time on 28.03.2027 and back on 31.10.2027.
 */
class PromotionPeriodTest extends TestCase
{
    public function test_a_winter_period_runs_from_local_midnight_to_the_midnight_after_the_last_day(): void
    {
        $period = PromotionPeriod::fromDates('2027-01-10', '2027-01-12');

        $this->assertSame('2027-01-09T23:00:00+00:00', $this->utc($period->startsAt));
        $this->assertSame('2027-01-12T23:00:00+00:00', $this->utc($period->endsBefore));
        $this->assertSame('2027-01-10T00:00:00+01:00', $period->startsAt->toIso8601String());
        $this->assertSame('2027-01-13T00:00:00+01:00', $period->endsBefore->toIso8601String());
    }

    /**
     * @return array<string, array{string, string, string, string, int}>
     */
    public static function clockChangeDays(): array
    {
        return [
            // 02:00 CET → 03:00 CEST: the day has 23 hours.
            'spring forward' => ['2027-03-28', '2027-03-27T23:00:00+00:00', '2027-03-28T22:00:00+00:00', '2027-03-29T00:00:00+02:00', 23],
            // 03:00 CEST → 02:00 CET: the day has 25 hours.
            'fall back' => ['2027-10-31', '2027-10-30T22:00:00+00:00', '2027-10-31T23:00:00+00:00', '2027-11-01T00:00:00+01:00', 25],
        ];
    }

    #[DataProvider('clockChangeDays')]
    public function test_a_one_day_period_on_a_clock_change_day_covers_the_whole_local_day(
        string $day,
        string $startUtc,
        string $endUtc,
        string $endLocal,
        int $hours,
    ): void {
        $period = PromotionPeriod::fromDates($day, $day);

        $this->assertSame($startUtc, $this->utc($period->startsAt));
        $this->assertSame($endUtc, $this->utc($period->endsBefore));
        $this->assertSame($endLocal, $period->endsBefore->toIso8601String());
        $this->assertSame($hours * 3600, $period->endsBefore->getTimestamp() - $period->startsAt->getTimestamp());
    }

    public function test_a_period_across_the_spring_change_ends_at_summer_time_midnight(): void
    {
        $period = PromotionPeriod::fromDates('2027-03-20', '2027-03-31');

        $this->assertSame('2027-03-19T23:00:00+00:00', $this->utc($period->startsAt));
        $this->assertSame('2027-03-31T22:00:00+00:00', $this->utc($period->endsBefore));
    }

    public function test_states_at_the_exact_boundaries(): void
    {
        $period = PromotionPeriod::fromDates('2027-10-30', '2027-10-31');
        $tz = PromotionPeriod::TIMEZONE;

        $this->assertSame(PromotionPeriod::SCHEDULED, $period->stateAt(CarbonImmutable::parse('2027-10-29 23:59:59.999999', $tz)));
        $this->assertSame(PromotionPeriod::ACTIVE, $period->stateAt(CarbonImmutable::parse('2027-10-30 00:00:00', $tz)));
        // The repeated hour of the autumn change is inside.
        $this->assertSame(PromotionPeriod::ACTIVE, $period->stateAt(CarbonImmutable::parse('2027-10-31T00:30:00+00:00')));
        $this->assertSame(PromotionPeriod::ACTIVE, $period->stateAt(CarbonImmutable::parse('2027-10-31 23:59:59', $tz)));
        $this->assertSame(PromotionPeriod::ACTIVE, $period->stateAt(CarbonImmutable::parse('2027-10-31 23:59:59.999999', $tz)));
        $this->assertSame(PromotionPeriod::ENDED, $period->stateAt(CarbonImmutable::parse('2027-11-01 00:00:00', $tz)));
        // The same moment expressed in UTC gives the same answer.
        $this->assertSame(PromotionPeriod::ENDED, $period->stateAt(CarbonImmutable::parse('2027-10-31T23:00:00+00:00')));
        $this->assertSame(PromotionPeriod::ACTIVE, $period->stateAt(CarbonImmutable::parse('2027-10-31T22:59:59+00:00')));
        $this->assertTrue($period->contains(CarbonImmutable::parse('2027-10-30 12:00', $tz)));
        $this->assertFalse($period->contains(CarbonImmutable::parse('2027-11-01 12:00', $tz)));
    }

    public function test_the_local_date_and_the_next_boundary_follow_the_salon_clock(): void
    {
        // 23:30 UTC on 9 January is already 10 January in Bratislava.
        $this->assertSame('2027-01-10', PromotionPeriod::localDate(CarbonImmutable::parse('2027-01-09T23:30:00+00:00')));
        $this->assertSame('2027-07-01', PromotionPeriod::localDate(CarbonImmutable::parse('2027-06-30T22:00:00+00:00')));

        // After 00:30 on the spring change day the next midnight is 23 hours later.
        $next = PromotionPeriod::nextBoundaryAfter(CarbonImmutable::parse('2027-03-27T23:30:00+00:00'));
        $this->assertSame('2027-03-28T22:00:00+00:00', $this->utc($next));
        $next = PromotionPeriod::nextBoundaryAfter(CarbonImmutable::parse('2027-10-31 23:59:59', PromotionPeriod::TIMEZONE));
        $this->assertSame('2027-10-31T23:00:00+00:00', $this->utc($next));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidPeriods(): array
    {
        return [
            'end before start' => ['2027-05-02', '2027-05-01'],
            'no such day' => ['2027-02-29', '2027-03-01'],
            'not a date' => ['2027-5-1', '2027-05-03'],
            'with a time' => ['2027-05-01 10:00', '2027-05-03'],
        ];
    }

    #[DataProvider('invalidPeriods')]
    public function test_invalid_periods_are_refused(string $startsOn, string $endsOn): void
    {
        $this->expectException(InvalidArgumentException::class);

        PromotionPeriod::fromDates($startsOn, $endsOn);
    }

    private function utc(CarbonImmutable $moment): string
    {
        return $moment->setTimezone('UTC')->toIso8601String();
    }
}
