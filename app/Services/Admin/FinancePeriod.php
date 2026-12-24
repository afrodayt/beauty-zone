<?php

namespace App\Services\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class FinancePeriod
{
    public const ZONE = 'Europe/Bratislava';

    public function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $until,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'master_id' => ['nullable', 'integer', 'min:1'],
            'service_id' => ['nullable', 'integer', 'min:1'],
            'device_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $today = CarbonImmutable::now(self::ZONE)->startOfDay();
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'], self::ZONE) : $today->startOfMonth();
        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'], self::ZONE) : $today;
        if ($to->lt($from) || $to->gt($from->addDays(365))) {
            throw ValidationException::withMessages(['to' => ['Выберите период не более 366 дней, от ранней даты к поздней.']]);
        }

        return new self($from, $to->addDay());
    }

    public function startUtc(): CarbonImmutable
    {
        return $this->from->utc();
    }

    public function endUtc(): CarbonImmutable
    {
        return $this->until->utc();
    }

    public function startDate(): string
    {
        return $this->from->toDateString();
    }

    public function endDate(): string
    {
        return $this->until->toDateString();
    }

    public function data(): array
    {
        return ['from' => $this->startDate(), 'to' => $this->until->subDay()->toDateString(), 'timezone' => self::ZONE];
    }
}
