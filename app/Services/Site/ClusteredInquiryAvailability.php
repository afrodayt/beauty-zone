<?php

namespace App\Services\Site;

use App\Enums\InquiryStatus;
use App\Enums\VisitStatus;
use App\Models\Device;
use App\Models\Service;
use App\Models\SiteInquiry;
use App\Models\User;
use App\Models\Visit;
use App\Services\Admin\CalendarService;
use App\Services\Admin\MasterScheduleService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Computes dates only. Virtual reservations are feasibility witnesses, not persisted appointments.
 * Every positive result fits the requested durations on actual eligible staff and required equipment.
 */
final class ClusteredInquiryAvailability
{
    private const SEARCH_LIMIT = 20000;

    public function __construct(private readonly MasterScheduleService $schedules) {}

    /** @return list<string> */
    public function dates(string $serviceCode, CarbonImmutable $monday, bool $locked = false): array
    {
        $now = CarbonImmutable::now(CalendarService::TIMEZONE);
        $today = $now->startOfDay();
        $maxDate = $today->addYear();
        $nextMonday = $monday->addWeek();
        if ($nextMonday->lte($today) || $monday->gt($maxDate)) {
            return [];
        }

        // The caller has the week mutex on writes. Select only existing inquiry ids, then
        // lock those rows (not empty ranges) before resources, matching InquiryService::book.
        $inquiriesQuery = SiteInquiry::query()->whereBetween('preferred_date', [
            $monday->toDateString(), $nextMonday->subDay()->toDateString(),
        ]);
        $inquiries = $locked
            ? SiteInquiry::query()->whereKey($inquiriesQuery->pluck('id')->all())->orderBy('id')->lockForUpdate()->get()
            : $inquiriesQuery->orderBy('id')->get();
        $pending = $inquiries->filter(static fn (SiteInquiry $inquiry): bool => in_array($inquiry->status, [InquiryStatus::NEW, InquiryStatus::CONTACTED], true));

        $serviceQuery = Service::withTrashed()->orderBy('id');
        $services = ($locked ? $serviceQuery->sharedLock() : $serviceQuery)->get()->keyBy('id');
        $byCode = $services->keyBy('code');
        $requested = $byCode->get($serviceCode);
        if ($requested === null || ! $requested->is_active || $requested->trashed()) {
            return [];
        }

        $masterQuery = User::query()->where('is_bookable', true)->orderBy('id');
        $masters = ($locked ? $masterQuery->lockForUpdate() : $masterQuery)->get()->keyBy('id');
        $deviceQuery = Device::query()->orderBy('id');
        $devices = ($locked ? $deviceQuery->lockForUpdate() : $deviceQuery)->get()->keyBy('id');

        // Locking read is essential when a waiting transaction previously established a
        // repeatable-read snapshot. Include prior-day visits that extend across midnight.
        $visitQuery = Visit::query()->whereIn('visit_status', VisitStatus::occupying())
            ->where('starts_at', '>', $monday->utc()->subMinutes(Service::MAX_DURATION_MINUTES))
            ->where('starts_at', '<', $nextMonday->utc())->orderBy('id');
        $visits = ($locked ? $visitQuery->sharedLock() : $visitQuery)->get();

        $anchors = [];
        $available = [];
        for ($offset = 0; $offset < 7; $offset++) {
            $date = $monday->addDays($offset);
            $day = $date->toDateString();
            $dayStart = $date->getTimestamp();
            $dayEnd = $date->addDay()->getTimestamp();
            $dayPending = $pending->filter(static fn (SiteInquiry $inquiry): bool => $inquiry->preferred_date?->toDateString() === $day);
            // A completed, noncancelled visit still anchors its day (even after its
            // occupied interval has ended). Only future/ongoing portions consume capacity.
            $anchorVisits = $visits->filter(static fn (Visit $visit): bool => $visit->starts_at->getTimestamp() < $dayEnd
                && $visit->endsAt()->getTimestamp() > $dayStart);
            $dayVisits = $anchorVisits->filter(static fn (Visit $visit): bool => $visit->endsAt()->getTimestamp() > $now->getTimestamp());
            if ($dayPending->isNotEmpty() || $anchorVisits->isNotEmpty()) {
                $anchors[] = $offset;
            }
            if ($date->lt($today) || $date->gt($maxDate)) {
                continue;
            }
            if ($this->dayCanFit($date, $now, $requested, $dayPending, $dayVisits, $services, $byCode, $masters, $devices)) {
                $available[$offset] = $day;
            }
        }
        if ($anchors === [] || $available === []) {
            return array_values($available);
        }
        $active = array_intersect_key($available, array_flip($anchors));
        if ($active !== []) {
            return array_values($active);
        }
        // Every existing day is full or unavailable for this service. Open the nearest
        // genuinely available day(s) in this same week; ties may show both sides.
        $distances = [];
        foreach ($available as $offset => $day) {
            $distances[$offset] = min(array_map(static fn (int $anchor): int => abs($offset - $anchor), $anchors));
        }
        $minimum = min($distances);

        return array_values(array_filter($available, static fn (int $offset): bool => $distances[$offset] === $minimum, ARRAY_FILTER_USE_KEY));
    }

    private function dayCanFit(CarbonImmutable $date, CarbonImmutable $now, Service $requested, Collection $pending,
        Collection $visits, Collection $services, Collection $byCode, Collection $masters, Collection $devices): bool
    {
        $windows = [];
        $start = (string) config('site_booking.unrestricted_start');
        $end = (string) config('site_booking.unrestricted_end');
        foreach ($masters as $master) {
            $window = $this->schedules->inquiryWindow($master, $date, $start, $end);
            if ($window !== null) {
                $window[0] = max($window[0], (int) ceil($now->getTimestamp() / 60) * 60);
                if ($window[1] > $window[0]) {
                    $windows[$master->id] = $window;
                }
            }
        }
        if ($windows === []) {
            return false;
        }

        $masterBusy = [];
        $deviceBusy = [];
        $demands = [];
        foreach ($visits as $visit) {
            $interval = [$visit->starts_at->getTimestamp(), $visit->endsAt()->getTimestamp()];
            $service = $services->get($visit->service_id);
            $effectiveDevice = $visit->device_id ?? $service?->required_device_id;
            if ($effectiveDevice !== null) {
                $deviceBusy[$effectiveDevice][] = $interval;
            }
            if ($visit->master_id !== null) {
                $masterBusy[$visit->master_id][] = $interval;

                continue;
            }
            // Legacy/manual visits without a master still need human capacity. If their
            // time intersects public working hours, allocate a qualified master virtually.
            // The real device is already counted, so do not allocate it twice.
            $overlaps = array_filter($windows, static fn (array $window): bool => $interval[0] < $window[1] && $interval[1] > $window[0]);
            if ($overlaps === []) {
                continue;
            }
            if ($service === null) {
                return false;
            }
            $fixedStart = max($interval[0], $date->getTimestamp(), (int) ceil($now->getTimestamp() / 60) * 60);
            $fixedEnd = min($interval[1], $date->addDay()->getTimestamp());
            if ($fixedEnd <= $fixedStart) {
                continue;
            }
            $eligible = $this->eligible($service, $masters, $windows);
            if ($eligible === []) {
                return false;
            }
            $demands[] = ['eligible' => $eligible, 'device' => null, 'seconds' => $fixedEnd - $fixedStart, 'fixed' => $fixedStart];
        }

        // Only NEW/CONTACTED requests reserve virtual capacity. A BOOKED request is
        // represented by its actual visit, even if an administrator changed the date.
        foreach ($pending as $inquiry) {
            $service = $byCode->get($inquiry->service_id);
            $demand = $this->demand($service, $masters, $windows, $devices);
            if ($demand === null) {
                return false; // unresolved demand: never invent availability
            }
            $demands[] = $demand;
        }
        $candidate = $this->demand($requested, $masters, $windows, $devices);
        if ($candidate === null) {
            return false;
        }
        $demands[] = $candidate;

        // A cheap capacity bound keeps overloaded days fast before searching intervals.
        $totalAvailable = 0;
        foreach ($windows as $id => $window) {
            foreach ($this->freeIntervals($window, $masterBusy[$id] ?? []) as $free) {
                $totalAvailable += $free[1] - $free[0];
            }
        }
        if (array_sum(array_column($demands, 'seconds')) > $totalAvailable) {
            return false;
        }
        // Fixed bookings first, then the least flexible and longest requests. The
        // bounded backtracking tries both edges of each free interval and every
        // eligible master. A failure is conservative; a success is a concrete witness.
        usort($demands, static fn (array $a, array $b): int => ($b['fixed'] !== null) <=> ($a['fixed'] !== null)
            ?: count($a['eligible']) <=> count($b['eligible'])
            ?: $b['seconds'] <=> $a['seconds']);
        $budget = self::SEARCH_LIMIT;

        return $this->pack($demands, 0, $windows, $masterBusy, $deviceBusy, $budget);
    }

    /** @return list<int> */
    private function eligible(Service $service, Collection $masters, array $windows): array
    {
        return $masters->filter(static fn (User $master): bool => isset($windows[$master->id])
            && $master->canPerformService($service->id))->keys()->all();
    }

    private function demand(?Service $service, Collection $masters, array $windows, Collection $devices): ?array
    {
        if ($service === null || ! $service->is_active || $service->trashed()) {
            return null;
        }
        $device = $service->required_device_id;
        if (($device === null && in_array($service->code, config('site_booking.required_device_services', []), true))
            || ($device !== null && ! $devices->has($device))) {
            return null;
        }
        $eligible = $this->eligible($service, $masters, $windows);
        $minutes = $service->bookingMinutes();
        if ($eligible === [] || $minutes < 1 || $minutes > Service::MAX_DURATION_MINUTES) {
            return null;
        }

        return ['eligible' => $eligible, 'device' => $device, 'seconds' => $minutes * 60, 'fixed' => null];
    }

    /** @return list<array{0: int, 1: int}> */
    private function freeIntervals(array $window, array $busy): array
    {
        usort($busy, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        [$cursor, $end] = $window;
        $free = [];
        foreach ($busy as [$from, $to]) {
            if ($to <= $cursor || $from >= $end) {
                continue;
            }
            if ($from > $cursor) {
                $free[] = [$cursor, min($from, $end)];
            }
            $cursor = max($cursor, $to);
            if ($cursor >= $end) {
                break;
            }
        }
        if ($cursor < $end) {
            $free[] = [$cursor, $end];
        }

        return $free;
    }

    private function pack(array $demands, int $index, array $windows, array $masterBusy, array $deviceBusy, int &$budget): bool
    {
        if ($index >= count($demands)) {
            return true;
        }
        if (--$budget < 0) {
            return false;
        }
        $demand = $demands[$index];
        $device = $demand['device'];
        foreach ($demand['eligible'] as $master) {
            $busy = [...($masterBusy[$master] ?? []), ...($device === null ? [] : ($deviceBusy[$device] ?? []))];
            foreach ($this->freeIntervals($windows[$master], $busy) as [$from, $to]) {
                $seconds = $demand['seconds'];
                $fixed = $demand['fixed'];
                if ($to - $from < $seconds || ($fixed !== null && ($fixed < $from || $fixed + $seconds > $to))) {
                    continue;
                }
                $starts = $fixed !== null ? [$fixed] : array_unique([$from, $to - $seconds]);
                foreach ($starts as $start) {
                    $interval = [$start, $start + $seconds];
                    $nextMasterBusy = $masterBusy;
                    $nextMasterBusy[$master][] = $interval;
                    $nextDeviceBusy = $deviceBusy;
                    if ($device !== null) {
                        $nextDeviceBusy[$device][] = $interval;
                    }
                    if ($this->pack($demands, $index + 1, $windows, $nextMasterBusy, $nextDeviceBusy, $budget)) {
                        return true;
                    }
                    if ($budget < 0) {
                        return false;
                    }
                }
            }
        }

        return false;
    }
}
