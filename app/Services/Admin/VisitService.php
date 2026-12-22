<?php

namespace App\Services\Admin;

use App\DTO\Admin\VisitData;
use App\Enums\PackageStatus;
use App\Enums\VisitStatus;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\Device;
use App\Models\PackageRedemption;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VisitService
{
    /** A deadlock with another booking is retried; every attempt re-reads its data. */
    private const TRANSACTION_ATTEMPTS = 3;

    private const LOADED_RELATIONS = ['client', 'service', 'device', 'master', 'clientPackage', 'packageRedemption'];

    public function create(VisitData $data): Visit
    {
        return DB::transaction(function () use ($data): Visit {
            $deviceId = $this->reserveResources($data);
            $visit = Visit::query()->create($this->attributes($data, $deviceId));

            $this->syncPackageRedemption($visit, $data);
            $this->syncClientLastVisit($visit);

            return $visit->fresh(self::LOADED_RELATIONS);
        }, self::TRANSACTION_ATTEMPTS);
    }

    public function update(Visit $visit, VisitData $data): Visit
    {
        return DB::transaction(function () use ($visit, $data): Visit {
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            $deviceId = $this->reserveResources($data, $visit->id);
            $visit->fill($this->attributes($data, $deviceId))->save();

            $this->syncPackageRedemption($visit, $data);
            $this->syncClientLastVisit($visit);

            return $visit->fresh(self::LOADED_RELATIONS);
        }, self::TRANSACTION_ATTEMPTS);
    }

    public function delete(Visit $visit): void
    {
        DB::transaction(function () use ($visit): void {
            $this->revertRedemptionIfExists($visit);
            $visit->delete();
            $this->refreshClientLastVisit($visit->client_id);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(VisitData $data, ?int $deviceId): array
    {
        return [
            'client_id' => $data->clientId,
            'service_id' => $data->serviceId,
            'device_id' => $deviceId,
            'master_id' => $data->masterId,
            'client_package_id' => $data->clientPackageId,
            'zone' => $data->zone,
            'starts_at' => $data->startsAtUtc,
            'price' => $data->price,
            'payment_method' => $data->paymentMethod,
            'visit_status' => $data->visitStatus,
            'master_comment' => $data->masterComment,
            'deduct_from_package' => $data->deductFromPackage,
        ];
    }

    /**
     * Locks the master and the device of the visit, checks that both are free and returns the device
     * to store: the one configured for the service, whatever the request says, or the requested one.
     *
     * The locks (always service, master, device) are held until the transaction ends, so bookings that
     * share a master or a device run one after another. They must come before any plain SELECT: under
     * REPEATABLE READ (MySQL) the first one fixes the snapshot, and a snapshot taken before the locks
     * would miss a visit committed while this transaction was waiting.
     */
    private function reserveResources(VisitData $data, ?int $ignoreVisitId = null): ?int
    {
        // Shared: bookings only need the mapping and the duration not to change under them.
        $service = Service::withTrashed()->sharedLock()->findOrFail($data->serviceId);
        $deviceId = $service->required_device_id ?? $data->deviceId;

        if ($data->masterId !== null) {
            User::query()->whereKey($data->masterId)->lockForUpdate()->first(['id']);
        }

        $device = $deviceId === null ? null : Device::withTrashed()->lockForUpdate()->find($deviceId);

        if (! in_array($data->visitStatus, VisitStatus::occupying(), true)) {
            return $deviceId;
        }

        if ($service->required_device_id !== null && ($device === null || $device->trashed())) {
            throw ValidationException::withMessages([
                'device_id' => ['Аппарат, закреплённый за услугой, удалён. Закрепите за услугой другой аппарат.'],
            ]);
        }

        $this->ensureNoConflict($data, $service, $device, $ignoreVisitId);

        return $deviceId;
    }

    /**
     * Visits occupy [start, end): one may begin exactly when another ends.
     */
    private function ensureNoConflict(VisitData $data, Service $service, ?Device $device, ?int $ignoreVisitId): void
    {
        if ($data->masterId === null && $device === null) {
            return;
        }

        $startsAt = $data->startsAtUtc;
        $endsAt = $startsAt->addMinutes($service->duration_minutes ?: Service::DEFAULT_DURATION_MINUTES);

        $overlapping = Visit::query()
            ->with(['service' => static fn ($query) => $query->withTrashed()])
            ->whereIn('visit_status', VisitStatus::occupying())
            ->where('starts_at', '<', $endsAt)
            ->where('starts_at', '>', $startsAt->subMinutes(Service::longestDurationMinutes()))
            ->when($ignoreVisitId !== null, static fn ($query) => $query->whereKeyNot($ignoreVisitId))
            ->orderBy('starts_at')
            ->get()
            ->filter(static fn (Visit $visit): bool => $visit->endsAt()->gt($startsAt));

        foreach ($overlapping as $visit) {
            if ($data->masterId !== null && $visit->master_id === $data->masterId) {
                $this->failBusy('Мастер уже занят', $visit);
            }

            // A visit saved before its service got a required device has none stored, but still uses it.
            if ($device !== null && ($visit->device_id ?? $visit->service?->required_device_id) === $device->id) {
                $this->failBusy("Аппарат «{$device->name}» уже занят", $visit);
            }
        }
    }

    private function failBusy(string $reason, Visit $visit): never
    {
        $from = $visit->starts_at->toImmutable()->setTimezone(CalendarService::TIMEZONE);
        $to = $visit->endsAt()->setTimezone(CalendarService::TIMEZONE);

        throw ValidationException::withMessages([
            'starts_at' => [sprintf(
                '%s: %s с %s до %s. Выберите другое время.',
                $reason,
                $from->format('d.m.Y'),
                $from->format('H:i'),
                $to->format('H:i')
            )],
        ]);
    }

    private function syncPackageRedemption(Visit $visit, VisitData $data): void
    {
        $this->revertRedemptionIfExists($visit);

        if (! $data->deductFromPackage) {
            return;
        }

        if ($data->clientPackageId === null) {
            throw ValidationException::withMessages([
                'client_package_id' => ['Для списания процедуры выберите пакет.'],
            ]);
        }

        $package = ClientPackage::query()
            ->whereKey($data->clientPackageId)
            ->lockForUpdate()
            ->firstOrFail();

        if ($package->client_id !== $data->clientId) {
            throw ValidationException::withMessages([
                'client_package_id' => ['Пакет не принадлежит выбранному клиенту.'],
            ]);
        }

        if ($package->status !== PackageStatus::ACTIVE) {
            throw ValidationException::withMessages([
                'client_package_id' => ['Пакет неактивен и не может быть списан.'],
            ]);
        }

        if ($package->expires_at !== null && $package->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'client_package_id' => ['Срок действия пакета истек.'],
            ]);
        }

        if ($package->remaining_procedures <= 0) {
            throw ValidationException::withMessages([
                'client_package_id' => ['В пакете закончились процедуры.'],
            ]);
        }

        $package->remaining_procedures -= 1;
        if ($package->remaining_procedures === 0) {
            $package->status = PackageStatus::EXHAUSTED;
        }
        $package->save();

        PackageRedemption::query()->create([
            'client_package_id' => $package->id,
            'visit_id' => $visit->id,
            'procedures_deducted' => 1,
            'redeemed_at' => $data->startsAtUtc,
            'note' => 'Auto redemption on visit save',
        ]);
    }

    private function revertRedemptionIfExists(Visit $visit): void
    {
        $redemption = PackageRedemption::query()
            ->where('visit_id', $visit->id)
            ->lockForUpdate()
            ->first();

        if ($redemption === null) {
            return;
        }

        $package = ClientPackage::query()->whereKey($redemption->client_package_id)->lockForUpdate()->first();
        if ($package !== null) {
            $package->remaining_procedures = min(
                $package->total_procedures,
                $package->remaining_procedures + $redemption->procedures_deducted
            );

            if ($package->status === PackageStatus::EXHAUSTED && $package->remaining_procedures > 0) {
                $package->status = PackageStatus::ACTIVE;
            }

            $package->save();
        }

        $redemption->delete();
    }

    private function syncClientLastVisit(Visit $visit): void
    {
        if ($visit->visit_status === VisitStatus::ARRIVED) {
            Client::query()->whereKey($visit->client_id)->update(['last_visit_at' => $visit->starts_at]);
            return;
        }

        $this->refreshClientLastVisit($visit->client_id);
    }

    private function refreshClientLastVisit(int $clientId): void
    {
        $lastVisitAt = Visit::query()
            ->where('client_id', $clientId)
            ->where('visit_status', VisitStatus::ARRIVED->value)
            ->max('starts_at');

        Client::query()->whereKey($clientId)->update(['last_visit_at' => $lastVisitAt]);
    }
}
