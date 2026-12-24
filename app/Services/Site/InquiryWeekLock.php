<?php

namespace App\Services\Site;

use App\Models\Service;
use App\Services\Admin\CalendarService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** A transactional mutex per ISO week. The row contains no booking/personal data. */
final class InquiryWeekLock
{
    public static function monday(CarbonInterface|string $date): CarbonImmutable
    {
        $local = is_string($date) ? CarbonImmutable::parse($date, CalendarService::TIMEZONE)
            : $date->toImmutable()->setTimezone(CalendarService::TIMEZONE);

        return $local->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
    }

    /** Lock any week a visit might intersect, before the service duration is read under lock. */
    public function lockVisit(CarbonInterface $start, CarbonInterface|string|null ...$otherDates): void
    {
        $this->lock($start, $start->toImmutable()->addMinutes(Service::MAX_DURATION_MINUTES)->subSecond(), ...$otherDates);
    }

    /** Acquire before inquiry, service, master, device, client and visit row locks. */
    public function lock(CarbonInterface|string|null ...$dates): void
    {
        $weeks = [];
        foreach ($dates as $date) {
            if ($date !== null) {
                $weeks[self::monday($date)->toDateString()] = true;
            }
        }
        ksort($weeks);
        foreach (array_keys($weeks) as $week) {
            $row = DB::table('site_inquiry_weeks')->where('week_start', $week)->lockForUpdate()->first();
            if ($row === null) {
                DB::table('site_inquiry_weeks')->insertOrIgnore(['week_start' => $week]);
                DB::table('site_inquiry_weeks')->where('week_start', $week)->lockForUpdate()->first();
            }
        }
    }
}
