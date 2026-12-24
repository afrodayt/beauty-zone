<?php

namespace App\Services\Admin;

use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MasterScheduleService
{
    private const MAX_EXCEPTION_DAYS = 366;

    /**
     * @param  list<array{start?: string|null, end?: string|null}|null>|null  $weekly
     * @param  list<array<string, mixed>>  $exceptions
     * @return array{user: User, conflict: bool}
     */
    public function update(User $user, ?array $weekly, array $exceptions, int $version): array
    {
        if ($weekly !== null) {
            // Nested validation can return numeric keys in a different insertion ordering
            // (null days first). Canonicalize by ISO weekday index, not insertion order.
            $ordered = [];
            for ($index = 0; $index < 7; $index++) {
                $day = $weekly[$index] ?? null;
                $ordered[] = $day === null ? null : $this->validatedShift($day, 'weekly_schedule');
            }
            $weekly = $ordered;
        }
        $exceptions = $this->validatedExceptions($exceptions);

        // VisitService locks this same account for every new/changed booking. The
        // schedule and authorization checks therefore observe one committed version.
        return DB::transaction(function () use ($user, $weekly, $exceptions, $version): array {
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($current->schedule_version !== $version) {
                return ['user' => $current, 'conflict' => true];
            }

            $current->weekly_schedule = $weekly;
            $current->schedule_exceptions = $exceptions;
            $current->schedule_version++;
            $current->save();

            return ['user' => $current, 'conflict' => false];
        }, 3);
    }

    /**
     * Evaluate the full half-open visit interval [start, end) in salon-local dates.
     * Each configured day has just one same-day shift. An unrestricted day carries
     * no boundary; another date touched by the interval can still be restricted.
     * UTC comparisons account for the actual elapsed visit duration through DST.
     */
    public function ensureAvailable(?User $master, CarbonImmutable $startsAt, int $minutes): void
    {
        if ($master === null || ($master->weekly_schedule === null && empty($master->schedule_exceptions))) {
            return;
        }

        $endsAt = $startsAt->addMinutes($minutes);
        $timezone = CalendarService::TIMEZONE;
        $firstDate = CarbonImmutable::parse($startsAt->setTimezone($timezone)->toDateString(), 'UTC');
        // A visit ending exactly at midnight does not occupy the following day.
        $lastDate = CarbonImmutable::parse($endsAt->subSecond()->setTimezone($timezone)->toDateString(), 'UTC');

        for ($date = $firstDate; $date->lte($lastDate); $date = $date->addDay()) {
            $rule = $this->ruleForDate($master, $date);

            if ($rule === null) {
                continue;
            }

            if ($rule === []) {
                $this->unavailable('У мастера выходной '.$date->format('d.m.Y').'. Выберите другого мастера или день.');
            }

            $shiftStart = $this->uniqueWallTime($date->toDateString(), $rule['start']);
            $shiftEnd = $this->uniqueWallTime($date->toDateString(), $rule['end']);

            // Recurring hours are valid on ordinary days; when a boundary falls in
            // an absent or repeated DST hour the intended instant is unclear. Fail
            // closed on that date until the administrator sets an explicit exception.
            if ($shiftStart === null || $shiftEnd === null || ! $shiftStart->lt($shiftEnd)) {
                $this->unavailable('Границы графика неоднозначны из-за перевода часов '.$date->format('d.m.Y').'. Уточните часы в исключении.');
            }

            if ($startsAt->lt($shiftStart) || $endsAt->gt($shiftEnd)) {
                $this->unavailable('Визит должен полностью помещаться в рабочие часы мастера '.$date->format('d.m.Y')
                    .' ('.$rule['start'].'–'.$rule['end'].', Братислава).');
            }
        }
    }

    /**
     * Internal civil-day availability, not public slots. The fallback applies only to
     * unrestricted days; explicit weekly hours and dated exceptions always win.
     *
     * @return array{0: int, 1: int}|null UTC epoch boundaries
     */
    public function inquiryWindow(User $master, CarbonImmutable $date, string $fallbackStart, string $fallbackEnd): ?array
    {
        $rule = $this->ruleForDate($master, $date) ?? ['start' => $fallbackStart, 'end' => $fallbackEnd];
        if ($rule === []) {
            return null;
        }
        $pattern = '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/';
        if (! preg_match($pattern, $rule['start']) || ! preg_match($pattern, $rule['end'])) {
            return null;
        }
        $start = $this->uniqueWallTime($date->toDateString(), $rule['start']);
        $end = $this->uniqueWallTime($date->toDateString(), $rule['end']);

        return $start !== null && $end !== null && $start->lt($end)
            ? [$start->getTimestamp(), $end->getTimestamp()] : null;
    }

    /** @return array{start: string, end: string}|array{}|null */
    private function ruleForDate(User $master, CarbonImmutable $date): ?array
    {
        $day = $date->toDateString();
        foreach ($master->schedule_exceptions ?? [] as $exception) {
            if ($exception['from'] <= $day && $day <= $exception['to']) {
                return $exception['type'] === 'closed' ? [] : ['start' => $exception['start'], 'end' => $exception['end']];
            }
        }

        $weekly = $master->weekly_schedule;

        return $weekly === null ? null : ($weekly[$date->dayOfWeekIso - 1] ?? []);
    }

    /** @return array{start: string, end: string} */
    private function validatedShift(array $shift, string $field): array
    {
        $start = $shift['start'] ?? null;
        $end = $shift['end'] ?? null;
        $pattern = '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/';
        if (! is_string($start) || ! is_string($end) || ! preg_match($pattern, $start) || ! preg_match($pattern, $end) || $start >= $end) {
            throw ValidationException::withMessages([$field => ['Введите часы начала и окончания одной даты. Окончание должно быть позже начала; ночные смены не поддерживаются.']]);
        }

        return ['start' => $start, 'end' => $end];
    }

    /** @return list<array<string, string>> */
    private function validatedExceptions(array $exceptions): array
    {
        $normalized = [];
        foreach ($exceptions as $exception) {
            $from = CarbonImmutable::parse($exception['from'], 'UTC');
            $to = CarbonImmutable::parse($exception['to'], 'UTC');
            if ($from->gt($to) || $from->diffInDays($to) >= self::MAX_EXCEPTION_DAYS) {
                throw ValidationException::withMessages(['exceptions' => ['Укажите период исключения от 1 до 366 дней включительно.']]);
            }

            $row = ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'type' => $exception['type']];
            if ($exception['type'] === 'hours') {
                $shift = $this->validatedShift($exception, 'exceptions');
                // Exceptions specify concrete dates, so reject impossible/ambiguous
                // wall-time boundaries at save time instead of later at booking.
                for ($date = $from; $date->lte($to); $date = $date->addDay()) {
                    $start = $this->uniqueWallTime($date->toDateString(), $shift['start']);
                    $end = $this->uniqueWallTime($date->toDateString(), $shift['end']);
                    if ($start === null || $end === null || ! $start->lt($end)) {
                        throw ValidationException::withMessages(['exceptions' => ['Недопустимые или неоднозначные часы перевода времени '.$date->format('d.m.Y').'. Укажите другие границы.']]);
                    }
                }
                $row = [...$row, ...$shift];
            }
            $normalized[] = $row;
        }

        usort($normalized, static fn (array $a, array $b): int => strcmp($a['from'], $b['from']));
        $previousTo = null;
        foreach ($normalized as $row) {
            if ($previousTo !== null && $row['from'] <= $previousTo) {
                throw ValidationException::withMessages(['exceptions' => ['Периоды исключений одного мастера не должны пересекаться.']]);
            }
            $previousTo = $row['to'];
        }

        return $normalized;
    }

    /**
     * Resolve a local wall-clock minute only if it represents exactly one UTC
     * instant. PHP's ordinary date parser silently normalizes non-existing times
     * and picks one copy of a repeated hour; neither is safe for a shift boundary.
     */
    private function uniqueWallTime(string $date, string $time): ?CarbonImmutable
    {
        $wall = $date.' '.$time;
        $naive = CarbonImmutable::createFromFormat('!Y-m-d H:i', $wall, 'UTC')->getTimestamp();
        $zone = new DateTimeZone(CalendarService::TIMEZONE);
        $offsets = array_unique(array_column($zone->getTransitions($naive - 172800, $naive + 172800), 'offset'));
        $matches = [];
        foreach ($offsets as $offset) {
            $candidate = CarbonImmutable::createFromTimestampUTC($naive - $offset);
            if ($candidate->setTimezone($zone)->format('Y-m-d H:i') === $wall) {
                $matches[] = $candidate;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function unavailable(string $message): never
    {
        throw ValidationException::withMessages(['starts_at' => [$message]]);
    }
}
