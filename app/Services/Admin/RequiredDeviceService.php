<?php

namespace App\Services\Admin;

use App\Enums\VisitStatus;
use App\Models\Device;
use App\Models\Service;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Which device a service requires. Assigning and deleting a device both lock its row, so a deleted
 * device never ends up required. Lock order is the one of VisitService: service, device, visits.
 */
class RequiredDeviceService
{
    private const TRANSACTION_ATTEMPTS = 3;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createService(array $attributes): Service
    {
        return DB::transaction(function () use ($attributes): Service {
            if (isset($attributes['required_device_id'])) {
                $this->lockAvailableDevice((int) $attributes['required_device_id']);
            }

            return Service::query()->create($attributes);
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * Changes only the required device. Unfinished visits of the service that have no device get the new
     * one, because they will need it; visits that already have a device keep it. Nothing is rescheduled:
     * overlaps are counted in the result and marked in the calendar.
     *
     * @return array{service: Service, allocated_visits: int, conflicting_visits: int}
     */
    public function assign(Service $service, ?int $deviceId): array
    {
        return DB::transaction(function () use ($service, $deviceId): array {
            $service = Service::query()->lockForUpdate()->findOrFail($service->id);

            if ($deviceId !== null) {
                $this->lockAvailableDevice($deviceId);
            }

            $service->update(['required_device_id' => $deviceId]);

            if ($deviceId === null) {
                return ['service' => $service, 'allocated_visits' => 0, 'conflicting_visits' => 0];
            }

            $now = now('UTC')->toImmutable();
            $unfinished = static fn () => Visit::query()
                ->whereIn('visit_status', VisitStatus::occupying())
                ->where('starts_at', '>', $now->subMinutes(Service::MAX_DURATION_MINUTES))
                ->orderBy('id')
                ->lockForUpdate();
            $hasNotEnded = static fn (Visit $visit): bool => $visit->endsAt()->gt($now);

            $toAllocate = $unfinished()
                ->where('service_id', $service->id)
                ->whereNull('device_id')
                ->get()
                ->filter($hasNotEnded);
            Visit::query()->whereKey($toAllocate->modelKeys())->update(['device_id' => $deviceId]);

            $onDevice = $unfinished()->where('device_id', $deviceId)->get()->filter($hasNotEnded);

            return [
                'service' => $service,
                'allocated_visits' => $toAllocate->count(),
                'conflicting_visits' => count(CalendarService::conflictingIds($onDevice)),
            ];
        }, self::TRANSACTION_ATTEMPTS);
    }

    public function deleteDevice(Device $device): void
    {
        DB::transaction(function () use ($device): void {
            $device = Device::query()->lockForUpdate()->findOrFail($device->id);
            // A locking read sees the latest assignment even inside an older snapshot.
            $service = Service::query()->where('required_device_id', $device->id)->sharedLock()->first();

            if ($service !== null) {
                throw ValidationException::withMessages([
                    'device' => ["Аппарат закреплён за услугой «{$service->name}». Сначала измените закрепление."],
                ]);
            }

            $device->delete();
        }, self::TRANSACTION_ATTEMPTS);
    }

    private function lockAvailableDevice(int $deviceId): void
    {
        if (Device::query()->lockForUpdate()->find($deviceId) === null) {
            throw ValidationException::withMessages([
                'required_device_id' => ['Выбранный аппарат не найден или удалён.'],
            ]);
        }
    }
}
