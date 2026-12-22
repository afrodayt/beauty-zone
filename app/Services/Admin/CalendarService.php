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

        $events = Visit::query()
            ->with([
                'client:id,full_name',
                'service' => static fn ($query) => $query->withTrashed()->select(['id', 'name', 'color', 'duration_minutes']),
                'device' => static fn ($query) => $query->withTrashed()->select(['id', 'name']),
                'master:id,name',
            ])
            ->when($masterId !== null, static fn ($query) => $query->where('master_id', $masterId))
            // Also visits that started before the period and are still going on when it begins.
            ->where('starts_at', '>', $fromUtc->subMinutes(Service::longestDurationMinutes()))
            ->where('starts_at', '<=', $toUtc)
            ->orderBy('starts_at')
            ->get()
            ->filter(static fn (Visit $visit): bool => $visit->endsAt()->gt($fromUtc))
            ->values();

        return [
            'view' => $view,
            'timezone' => self::TIMEZONE,
            'from_utc' => $fromUtc->toIso8601String(),
            'to_utc' => $toUtc->toIso8601String(),
            'events' => $this->mapEvents($events),
        ];
    }

    /**
     * @param  Collection<int, Visit>  $events
     * @return Collection<int, array<string, mixed>>
     */
    private function mapEvents(Collection $events): Collection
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
            'device_name' => $visit->device?->name,
        ]);
    }
}
