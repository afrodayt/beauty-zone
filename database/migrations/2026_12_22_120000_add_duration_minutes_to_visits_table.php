<?php

use App\Enums\VisitStatus;
use App\Models\Service;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/*
 * A visit keeps the duration and the device it was booked with: later changes of the service do not
 * move the end of existing visits or put them on another device.
 *
 * Backfill:
 * - duration: every visit gets the current duration of its service, the one it was shown with so far;
 * - device: only visits that still occupy time, have not ended and have no device, when their service
 *   requires one. Finished, canceled and already allocated visits are left alone. The ids are logged.
 *
 * Nothing is rescheduled. Overlaps that already exist stay and are marked in the calendar.
 * down() does not take the filled devices back.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Checked before any change: overlap queries look back only this far.
        $tooLong = DB::table('services')->where('duration_minutes', '>', Service::MAX_DURATION_MINUTES)->pluck('id');

        if ($tooLong->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'Services %s are longer than %d minutes. Fix their duration and run the migration again; nothing was changed.',
                $tooLong->implode(', '),
                Service::MAX_DURATION_MINUTES
            ));
        }

        // MySQL commits DDL at once, so a run that failed later may have left the column.
        if (! Schema::hasColumn('visits', 'duration_minutes')) {
            Schema::table('visits', function (Blueprint $table): void {
                $table->unsignedSmallInteger('duration_minutes')->default(Service::DEFAULT_DURATION_MINUTES);
            });
        }

        DB::transaction(function (): void {
            $this->backfill();
        });

        Schema::table('visits', function (Blueprint $table): void {
            // The overlap check locks what it reads; these keep it to one master's or device's few hours.
            $table->index(['master_id', 'starts_at']);
            $table->index(['device_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table): void {
            $table->dropIndex(['master_id', 'starts_at']);
            $table->dropIndex(['device_id', 'starts_at']);
        });
        Schema::table('visits', function (Blueprint $table): void {
            $table->dropColumn('duration_minutes');
        });
    }

    private function backfill(): void
    {
        $now = now('UTC')->toImmutable();
        $availableDevices = DB::table('devices')->whereNull('deleted_at')->pluck('id')->all();

        foreach (DB::table('services')->orderBy('id')->get(['id', 'duration_minutes', 'required_device_id']) as $service) {
            $minutes = (int) $service->duration_minutes ?: Service::DEFAULT_DURATION_MINUTES;
            DB::table('visits')->where('service_id', $service->id)->update(['duration_minutes' => $minutes]);

            if (! in_array($service->required_device_id, $availableDevices, true)) {
                continue;
            }

            $visitIds = DB::table('visits')
                ->where('service_id', $service->id)
                ->whereNull('device_id')
                ->whereNull('deleted_at')
                ->whereIn('visit_status', VisitStatus::occupying())
                ->where('starts_at', '>', $now->subMinutes($minutes))
                ->pluck('id');

            if ($visitIds->isNotEmpty()) {
                DB::table('visits')->whereIn('id', $visitIds)->update(['device_id' => $service->required_device_id]);
                Log::info('Visits were given the required device of their service.', [
                    'service_id' => $service->id,
                    'device_id' => $service->required_device_id,
                    'visit_ids' => $visitIds->all(),
                ]);
            }
        }
    }
};
