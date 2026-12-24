<?php

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_inquiry_weeks', function (Blueprint $table): void {
            $table->date('week_start')->primary();
        });
        Schema::table('site_inquiries', function (Blueprint $table): void {
            $table->index(['preferred_date', 'status']);
        });

        // Pure technical lock keys, never booking records. Pre-create ordinary weeks so
        // a caller already in an older MariaDB snapshot can wait on an existing row.
        $timezone = 'Europe/Bratislava';
        $today = CarbonImmutable::today($timezone);
        $weeks = [];
        $add = static function (CarbonImmutable $date) use (&$weeks): void {
            $weeks[$date->startOfWeek(CarbonInterface::MONDAY)->toDateString()] = true;
        };
        for ($date = $today->subYear()->startOfWeek(CarbonInterface::MONDAY); $date->lte($today->addYears(2)); $date = $date->addWeek()) {
            $add($date);
        }
        foreach (DB::table('site_inquiries')->whereNotNull('preferred_date')->select('preferred_date')->cursor() as $inquiry) {
            $add(CarbonImmutable::parse($inquiry->preferred_date, $timezone));
        }
        foreach (DB::table('visits')->select(['starts_at', 'duration_minutes'])->cursor() as $visit) {
            $start = CarbonImmutable::parse($visit->starts_at, 'UTC');
            $add($start->setTimezone($timezone));
            $add($start->addMinutes(max(1, (int) $visit->duration_minutes))->subSecond()->setTimezone($timezone));
        }
        foreach (array_chunk(array_keys($weeks), 200) as $chunk) {
            DB::table('site_inquiry_weeks')->insert(array_map(static fn (string $week): array => ['week_start' => $week], $chunk));
        }
    }

    public function down(): void
    {
        Schema::table('site_inquiries', function (Blueprint $table): void {
            $table->dropIndex(['preferred_date', 'status']);
        });
        Schema::dropIfExists('site_inquiry_weeks');
    }
};
