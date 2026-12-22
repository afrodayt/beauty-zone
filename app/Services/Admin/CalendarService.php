<?php

namespace App\Services\Admin;

use App\Models\Service;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class CalendarService
{
    /** Days and weeks of the calendar are the salon's local ones; the database stores UTC. */
    public const TIMEZONE = 'Europe/Bratislava';

    /**
     * @return array<string, mixed>
     */
    public function events(string $view, string $date, ?int $masterId = null): array
    {
        $point = CarbonImmutable::parse($date, self::TIMEZONE)->setTimezone(self::TIMEZONE);

        // Boundaries are taken in local time first, so a DST day is really 23 or 25 hours long.
        if ($view === 'week') {
            $fromUtc = $point->startOfWeek(CarbonInterface::MONDAY)->utc();
            $toUtc = $point->endOfWeek(CarbonInterface::SUNDAY)->utc();
        } else {
            $fromUtc = $point->startOfDay()->utc();
            $toUtc = $point->endOfDay()->utc();
        }

        // Loaded for all masters and beyond the period, to find every overlap of the shown visits. A shown visit
        // may start up to the longest duration before the period, and a visit overlapping it as much earlier again.
        $visits = Visit::query()
            ->with([
                'client:id,full_name',
                'service' => static fn ($query) => $query->withTrashed()->select(['id', 'name', 'color']),
                'device' => static fn ($query) => $query->withTrashed()->select(['id', 'name', 'deleted_at']),
                'master:id,name',
            ])
            ->where('starts_at', '>', $fromUtc->subMinutes(2 * Service::MAX_DURATION_MINUTES))
            ->where('starts_at', '<=', $toUtc->addMinutes(Service::MAX_DURATION_MINUTES))
            ->orderBy('starts_at')
            ->get();

        // Visits that started before the period and are still going on when it begins are shown too.
        $events = $visits
            ->filter(static fn (Visit $visit): bool => $visit->starts_at->lte($toUtc)
                && $visit->endsAt()->gt($fromUtc)
                && ($masterId === null || $visit->master_id === $masterId))
            ->values();

        return [
            'view' => $view,
            'timezone' => self::TIMEZONE,
            'from_utc' => $fromUtc->toIso8601String(),
            'to_utc' => $toUtc->toIso8601String(),
            'events' => $this->mapEvents($events, self::conflictingIds($visits)),
        ];
    }

    /**
     * Ids of active visits that overlap another active visit of the same master or on the same device.
     *
     * @param  Collection<int, Visit>  $visits
     * @return list<int>
     */
    public static function conflictingIds(Collection $visits): array
    {
        $active = $visits
            ->filter(static fn (Visit $visit): bool => $visit->visit_status->occupiesTime())
            ->sortBy('starts_at')
            ->values()
            ->all();
        $ids = [];

        foreach ($active as $index => $visit) {
            foreach (array_slice($active, $index + 1) as $later) {
                if ($later->starts_at->gte($visit->endsAt())) {
                    break;
                }

                if (($visit->master_id !== null && $visit->master_id === $later->master_id)
                    || ($visit->device_id !== null && $visit->device_id === $later->device_id)) {
                    $ids[$visit->id] = $visit->id;
                    $ids[$later->id] = $later->id;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * @param  Collection<int, Visit>  $events
     * @param  list<int>  $conflictingIds
     * @return Collection<int, array<string, mixed>>
     */
    private function mapEvents(Collection $events, array $conflictingIds): Collection
    {
        return $events->map(static fn (Visit $visit): array => [
            'id' => $visit->id,
            'title' => sprintf('%s - %s', $visit->client?->full_name ?? 'Client', $visit->service?->name ?? 'Service'),
            'starts_at' => $visit->starts_at->toIso8601String(),
            'ends_at' => $visit->endsAt()->toIso8601String(),
            'color' => $visit->service?->color ?? '#6c757d',
            'zone' => $visit->zone,
            'visit_status' => $visit->visit_status->value,
            'master_name' => $visit->master?->name,
            'device_id' => $visit->device_id,
            'device_name' => $visit->device?->trashed() ? "{$visit->device->name} (удалён)" : $visit->device?->name,
            'has_conflict' => in_array($visit->id, $conflictingIds, true),
        ]);
    }
}
