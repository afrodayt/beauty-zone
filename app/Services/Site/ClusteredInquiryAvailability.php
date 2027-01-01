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

    private const MAX_PENDING_PER_DAY = 256;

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
        $unknown = [];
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
            $fit = $this->dayCanFit($date, $now, $requested, $dayPending, $dayVisits, $services, $byCode, $masters, $devices);
            if ($fit === true) {
                $available[$offset] = $day;
            } elseif ($fit === null) {
                $unknown[] = $offset;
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
        // Unknown does not mean full. If an active or closer day could not be
        // decided within the search limit, don't spread new requests farther away.
        foreach ($unknown as $offset) {
            $distance = min(array_map(static fn (int $anchor): int => abs($offset - $anchor), $anchors));
            if ($distance < $minimum) {
                return [];
            }
        }

        return array_values(array_filter($available, static fn (int $offset): bool => $distances[$offset] === $minimum, ARRAY_FILTER_USE_KEY));
    }

    private function dayCanFit(CarbonImmutable $date, CarbonImmutable $now, Service $requested, Collection $pending,
        Collection $visits, Collection $services, Collection $byCode, Collection $masters, Collection $devices): ?bool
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
            $eligible = $this->eligible($service, $masters, $windows);
            // Other services' shifts must not widen the interval or supply capacity. With no
            // qualified master working that day, the visit holds only its device.
            $covering = array_intersect_key($overlaps, array_flip($eligible));
            if ($covering === []) {
                continue;
            }
            // Only the part inside qualified working hours needs public capacity; windows already start no earlier than now.
            $fixedStart = max($interval[0], min(array_column($covering, 0)));
            $fixedEnd = min($interval[1], max(array_column($covering, 1)));
            $demands[] = ['eligible' => array_keys($covering), 'device' => null, 'seconds' => $fixedEnd - $fixedStart, 'fixed' => $fixedStart];
        }

        // Only NEW/CONTACTED requests reserve virtual capacity. A BOOKED request is
        // represented by its actual visit, even if an administrator changed the date.
        if ($pending->count() > self::MAX_PENDING_PER_DAY) {
            return null;
        }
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
        // The shared hardware can never cover more elapsed time than its widest
        // possible public working window, minus existing device reservations.
        $deviceDemand = [];
        foreach ($demands as $demand) {
            if ($demand['device'] !== null) {
                $deviceDemand[$demand['device']] = ($deviceDemand[$demand['device']] ?? 0) + $demand['seconds'];
            }
        }
        $dayWindow = [min(array_column($windows, 0)), max(array_column($windows, 1))];
        foreach ($deviceDemand as $device => $seconds) {
            $free = 0;
            foreach ($this->freeIntervals($dayWindow, $deviceBusy[$device] ?? []) as [$from, $to]) {
                $free += $to - $from;
            }
            if ($seconds > $free) {
                return false;
            }
        }
        if (count($demands) > self::MAX_PENDING_PER_DAY + 1) {
            return null;
        }
        // Every flexible duration is a whole number of minutes. A feasible packing
        // can be shifted left to a boundary of a window, actual visit or other job.
        // The minute offsets of those boundaries cover even second-level legacy times.
        $residues = [0 => true];
        foreach ([...array_values($windows), ...array_merge(...array_values($masterBusy)), ...array_merge(...array_values($deviceBusy))] as [$from, $to]) {
            $residues[($from % 60 + 60) % 60] = true;
            $residues[($to % 60 + 60) % 60] = true;
        }
        foreach ($demands as $demand) {
            if ($demand['fixed'] !== null) {
                $residues[($demand['fixed'] % 60 + 60) % 60] = true;
                $residues[(($demand['fixed'] + $demand['seconds']) % 60 + 60) % 60] = true;
            }
        }
        ksort($residues);
        $budget = self::SEARCH_LIMIT;

        return $this->pack($demands, $windows, $masterBusy, $deviceBusy, array_keys($residues), $budget);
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

    /**
     * Minimum-remaining-values search: choose the demand with least current placement
     * flexibility first, then try every eligible master and the interval edges and
     * interior minute placements. null is budget exhaustion, not a proof of fullness.
     */
    private function pack(array $demands, array $windows, array $masterBusy, array $deviceBusy, array $residues, int &$budget): ?bool
    {
        if ($demands === []) {
            return true;
        }
        if (--$budget < 0) {
            return null;
        }
        $bestIndex = null;
        $bestScore = PHP_INT_MAX;
        $bestOptions = [];
        foreach ($demands as $index => $demand) {
            if (--$budget < 0) {
                return null;
            }
            $options = [];
            $score = 0;
            $device = $demand['device'];
            foreach ($demand['eligible'] as $master) {
                if (--$budget < 0) {
                    return null;
                }
                $busy = [...($masterBusy[$master] ?? []), ...($device === null ? [] : ($deviceBusy[$device] ?? []))];
                foreach ($this->freeIntervals($windows[$master], $busy) as [$from, $to]) {
                    $seconds = $demand['seconds'];
                    $fixed = $demand['fixed'];
                    if ($to - $from < $seconds || ($fixed !== null && ($fixed < $from || $fixed + $seconds > $to))) {
                        continue;
                    }
                    $options[] = [$master, $from, $to - $seconds];
                    // Selection heuristic only (not the definitive search).
                    $score += $fixed !== null ? 1 : (intdiv($to - $from - $seconds, 60) + 1) * count($residues);
                }
            }
            if ($options === []) {
                return false;
            }
            if ($score < $bestScore || ($score === $bestScore && $demand['seconds'] > ($demands[$bestIndex]['seconds'] ?? 0))) {
                $bestIndex = $index;
                $bestScore = $score;
                $bestOptions = $options;
            }
        }
        $selected = $demands[$bestIndex];
        unset($demands[$bestIndex]);
        $device = $selected['device'];
        foreach ($bestOptions as [$master, $from, $last]) {
            $starts = $selected['fixed'] !== null ? [$selected['fixed']] : $this->startTimes($from, $last, $residues);
            foreach ($starts as $start) {
                if (--$budget < 0) {
                    return null;
                }
                $interval = [$start, $start + $selected['seconds']];
                $nextMasterBusy = $masterBusy;
                $nextMasterBusy[$master][] = $interval;
                $nextDeviceBusy = $deviceBusy;
                if ($device !== null) {
                    $nextDeviceBusy[$device][] = $interval;
                }
                $fit = $this->pack($demands, $windows, $nextMasterBusy, $nextDeviceBusy, $residues, $budget);
                if ($fit !== false) {
                    return $fit;
                }
            }
        }

        return false;
    }

    /** Prefer edges quickly, then lazily enumerate the other feasible starts. */
    private function startTimes(int $from, int $last, array $residues): iterable
    {
        yield $from;
        if ($last !== $from) {
            yield $last;
        }
        foreach ($residues as $residue) {
            $offset = ($residue - ($from % 60 + 60) % 60 + 60) % 60;
            for ($start = $from + $offset; $start < $last; $start += 60) {
                if ($start !== $from) {
                    yield $start;
                }
            }
        }
    }
}
