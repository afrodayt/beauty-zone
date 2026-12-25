<?php

namespace App\Services\Admin;

use App\DTO\Admin\VisitData;
use App\Enums\PackageStatus;
use App\Enums\PaymentMethod;
use App\Enums\VisitStatus;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\Device;
use App\Models\PackageOperation;
use App\Models\PackageRedemption;
use App\Models\Payment;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Services\Site\InquiryWeekLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VisitService
{
    /**
     * A deadlock with another booking, or a snapshot it made stale, is retried; every attempt re-reads its data.
     * Inside a caller's transaction there is no retry here: the database has rolled back all of it, so
     * DeadlockException goes to the caller, who restarts the whole transaction (DB::transaction with attempts).
     */
    private const TRANSACTION_ATTEMPTS = 3;

    private const LOADED_RELATIONS = ['client', 'service', 'device', 'master', 'clientPackage', 'packageRedemption'];

    public function __construct(private readonly MasterScheduleService $schedules, private readonly InquiryWeekLock $weeks) {}

    /**
     * A new visit takes the duration and the required device from its service and keeps them from then on.
     */
    public function create(VisitData $data): Visit
    {
        return DB::transaction(function () use ($data): Visit {
            $this->weeks->lockVisit($data->startsAtUtc);
            $service = $this->lockService($data->serviceId);
            $this->ensureServiceActive($service);
            $deviceId = $service->required_device_id ?? $data->deviceId;
            $master = $this->lockMaster($data->masterId);
            $devices = $this->lockDevices([$deviceId]);
            $clients = $this->lockClients([$data->clientId]);
            $this->ensureClientActive($clients->get($data->clientId));
            $this->ensureMasterEligible($master, $data->masterId, $service);
            $minutes = $service->bookingMinutes();
            $this->schedules->ensureAvailable($master, $data->startsAtUtc, $minutes);

            $this->ensureDeviceNotDeleted($devices, $deviceId);

            if ($data->visitStatus->occupiesTime()) {
                $this->ensureNoConflict($data, $devices->get($deviceId), $minutes);
            }

            $deduct = $data->deductFromPackage && $data->visitStatus === VisitStatus::ARRIVED;
            $this->ensurePackageMethodIsUsed($data, $deduct, null);
            $visit = Visit::query()->create($this->attributes($data, $deviceId, $minutes, $deduct));

            $this->syncPackageRedemption($visit, $data, $deduct, true);
            $this->refreshClientLastVisit($visit->client_id);

            return $visit->fresh(self::LOADED_RELATIONS);
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * - Duration: kept, unless the service changes; then it is taken from the new service.
     * - Device: see deviceAfterUpdate().
     * - Free time is checked when the service, start, master or device changes, or when a canceled or missed
     *   visit becomes active again. Other edits (notes, price, SCHEDULED/ARRIVED, cancellation) are always
     *   possible, also for visits that already overlap.
     */
    public function update(Visit $visit, VisitData $data): Visit
    {
        $expectedClientId = $visit->client_id;

        return DB::transaction(function () use ($visit, $data, $expectedClientId): Visit {
            $expectedStart = $visit->starts_at->toImmutable();
            $this->weeks->lockVisit($data->startsAtUtc, $expectedStart, $visit->endsAt()->subSecond());
            $service = $this->lockService($data->serviceId);
            $master = $this->lockMaster($data->masterId);
            $devices = $this->lockDevices([$visit->device_id, $data->deviceId, $service->required_device_id]);
            $clients = $this->lockClients([$expectedClientId, $data->clientId]);
            // Locked after the resources, in the same order as everywhere, and read again: $visit may be stale.
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            abort_if(! $visit->starts_at->equalTo($expectedStart), 409, 'Время визита уже изменено. Откройте актуальный визит.');
            abort_if($visit->client_id !== $expectedClientId, 409, 'Клиент визита уже изменён. Откройте актуальный визит.');
            $redemption = PackageRedemption::query()->where('visit_id', $visit->id)->lockForUpdate()->first();
            $visit->setRelation('packageRedemption', $redemption);
            $serviceChanged = $visit->service_id !== $service->id;
            $deviceId = $this->deviceAfterUpdate($visit, $data, $service);
            $minutes = $serviceChanged ? $service->bookingMinutes() : $visit->duration_minutes;
            $statusChanged = $visit->visit_status !== $data->visitStatus;
            $deduct = $data->deductFromPackage
                && ($data->visitStatus === VisitStatus::ARRIVED || (! $statusChanged && $redemption !== null));

            if ($this->isRepeatedEdit($visit, $data, $this->attributes($data, $deviceId, $minutes, $deduct))) {
                return $visit->fresh(self::LOADED_RELATIONS);
            }

            $clientChanged = $visit->client_id !== $data->clientId;
            // Do not move a financial document or silently split the visit/payment between two clients.
            if ($clientChanged && Payment::withTrashed()->where('visit_id', $visit->id)->lockForUpdate()->first(['id']) !== null) {
                throw ValidationException::withMessages([
                    'client_id' => ['К визиту привязана оплата. Нельзя менять клиента без сверки финансовых документов.'],
                ]);
            }

            $bookingChanged = $serviceChanged
                || $visit->master_id !== $data->masterId
                || $visit->device_id !== $deviceId
                || ! $visit->starts_at->equalTo($data->startsAtUtc)
                || ($data->visitStatus->occupiesTime() && ! $visit->visit_status->occupiesTime());

            if ($clientChanged || $bookingChanged) {
                $this->ensureClientActive($clients->get($data->clientId));
            }

            if ($bookingChanged) {
                $this->ensureServiceActive($service);
                $this->ensureMasterEligible($master, $data->masterId, $service);
                $this->schedules->ensureAvailable($master, $data->startsAtUtc, $minutes);
            }

            $mustBeFree = $data->visitStatus->occupiesTime() && $bookingChanged;

            if ($mustBeFree) {
                // A visit saved before its service got a required device takes one as soon as it is rebooked.
                $deviceId ??= $service->required_device_id;
            }

            if ($deviceId !== null && ! $devices->has($deviceId)) {
                throw ValidationException::withMessages([
                    'device_id' => ['Визит только что изменил другой пользователь. Откройте его заново.'],
                ]);
            }

            if ($mustBeFree || $visit->device_id !== $deviceId) {
                $this->ensureDeviceNotDeleted($devices, $deviceId);
            }

            if ($mustBeFree) {
                $this->ensureNoConflict($data, $devices->get($deviceId), $minutes, $visit->id);
            }

            $this->ensurePackageMethodIsUsed($data, $deduct, $visit);
            $visit->fill($this->attributes($data, $deviceId, $minutes, $deduct))->save();

            $this->syncPackageRedemption($visit, $data, $deduct, $statusChanged && $data->visitStatus === VisitStatus::ARRIVED);
            foreach (array_unique([$expectedClientId, $visit->client_id]) as $clientId) {
                $this->refreshClientLastVisit($clientId);
            }

            return $visit->fresh(self::LOADED_RELATIONS);
        }, self::TRANSACTION_ATTEMPTS);
    }

    public function delete(Visit $visit): void
    {
        $expectedClientId = $visit->client_id;
        DB::transaction(function () use ($visit, $expectedClientId): void {
            $expectedStart = $visit->starts_at->toImmutable();
            $this->weeks->lockVisit($expectedStart);
            $this->lockClients([$expectedClientId]);
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            abort_if(! $visit->starts_at->equalTo($expectedStart), 409, 'Время визита уже изменено. Откройте актуальный визит.');
            abort_if($visit->client_id !== $expectedClientId, 409, 'Клиент визита уже изменён. Откройте актуальный визит.');
            $this->revertRedemptionIfExists($visit, 'Визит удалён');
            $visit->delete();
            $this->refreshClientLastVisit($visit->client_id);
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(VisitData $data, ?int $deviceId, int $minutes, bool $deduct): array
    {
        return [
            'client_id' => $data->clientId,
            'service_id' => $data->serviceId,
            'duration_minutes' => $minutes,
            'device_id' => $deviceId,
            'master_id' => $data->masterId,
            'client_package_id' => $deduct ? $data->clientPackageId : null,
            'zone' => $data->zone,
            'starts_at' => $data->startsAtUtc,
            'price' => $data->price,
            'payment_method' => $data->paymentMethod,
            'visit_status' => $data->visitStatus,
            'master_comment' => $data->masterComment,
            'deduct_from_package' => $deduct,
        ];
    }

    /**
     * An edit started from an older version of the visit is refused: it would silently undo what another user saved,
     * a package deduction included. Only the same edit sent again passes, and changes nothing.
     * Without a revision (an older client) the deduction must stay as it is.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function isRepeatedEdit(Visit $visit, VisitData $data, array $attributes): bool
    {
        $redemption = $visit->packageRedemption;
        $samePackage = $attributes['client_package_id'] === $redemption?->client_package_id;

        if ($data->revision === null) {
            abort_if(! $samePackage, 409, 'Списание из пакета нельзя изменить из старой версии страницы. Обновите её и откройте визит заново.');

            return false;
        }

        if (hash_equals($visit->revision(), $data->revision)) {
            return false;
        }

        if ($redemption?->covers_charge) {
            $attributes['payment_method'] = PaymentMethod::PACKAGE;
        }
        abort_unless(
            $samePackage && (clone $visit)->fill($attributes)->isClean(),
            409,
            'Визит уже изменил другой пользователь. Ваши правки не сохранены: откройте актуальный визит и повторите их.'
        );

        return true;
    }

    /**
     * An arrived visit marked as paid by a package without taking a procedure would look settled for nothing.
     * Visits already saved like that stay editable.
     */
    private function ensurePackageMethodIsUsed(VisitData $data, bool $deduct, ?Visit $saved): void
    {
        if ($deduct || $data->visitStatus !== VisitStatus::ARRIVED || $data->paymentMethod !== PaymentMethod::PACKAGE) {
            return;
        }

        $unchanged = $saved?->visit_status === VisitStatus::ARRIVED
            && $saved->payment_method === PaymentMethod::PACKAGE
            && $saved->packageRedemption === null;

        if (! $unchanged) {
            throw ValidationException::withMessages([
                'payment_method' => ['Метод «Пакет» требует списания. Отметьте «Списать процедуру из пакета» или выберите другой метод.'],
            ]);
        }
    }

    private function ensureServiceActive(Service $service): void
    {
        if (! $service->is_active || $service->trashed()) {
            throw ValidationException::withMessages(['service_id' => ['Услуга отключена. Выберите активную услугу.']]);
        }
    }

    /**
     * Shared: a booking only needs the service not to change under it.
     */
    private function lockService(int $serviceId): Service
    {
        return Service::withTrashed()->sharedLock()->findOrFail($serviceId);
    }

    private function lockMaster(?int $masterId): ?User
    {
        return $masterId === null ? null : User::query()->whereKey($masterId)->lockForUpdate()
            ->first(['id', 'is_bookable', 'all_services', 'qualified_service_ids', 'weekly_schedule', 'schedule_exceptions']);
    }

    private function ensureMasterEligible(?User $master, ?int $masterId, Service $service): void
    {
        if ($masterId === null) {
            return;
        }

        if ($master === null || ! $master->is_bookable) {
            throw ValidationException::withMessages(['master_id' => ['Мастер недоступен для новых записей. Выберите другого мастера.']]);
        }

        if (! $master->canPerformService($service->id)) {
            throw ValidationException::withMessages(['master_id' => ['Мастер не выполняет выбранную услугу. Выберите другого мастера.']]);
        }
    }

    /**
     * Held until the transaction ends, so bookings that share a master or a device run one after another.
     * The lock order is service, master, devices by id, clients by id, visit.
     *
     * @param  list<int|null>  $deviceIds
     * @return Collection<int, Device> by id, deleted ones included
     */
    private function lockDevices(array $deviceIds): Collection
    {
        return Device::withTrashed()
            ->whereKey(array_values(array_unique(array_filter($deviceIds))))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * The device a visit holds is never replaced on its own, even if the service now requires another one.
     * It changes with the service, or when the request names another allowed device: the required one, or
     * any device (or none) if the service requires none. A wrong device for a mapped service is ignored.
     */
    private function deviceAfterUpdate(Visit $visit, VisitData $data, Service $service): ?int
    {
        $required = $service->required_device_id;

        if ($visit->service_id !== $service->id) {
            return $required ?? $data->deviceId;
        }

        if ($data->deviceGiven && ($required === null || $data->deviceId === $required)) {
            return $data->deviceId;
        }

        return $visit->device_id;
    }

    /**
     * @param  Collection<int, Device>  $devices
     */
    private function ensureDeviceNotDeleted(Collection $devices, ?int $deviceId): void
    {
        if ($deviceId === null) {
            return;
        }

        $device = $devices->get($deviceId);

        if ($device === null || $device->trashed()) {
            throw ValidationException::withMessages([
                'device_id' => ['Аппарат удалён. Выберите другой или измените аппарат, закреплённый за услугой.'],
            ]);
        }
    }

    /**
     * Visits occupy [start, end): one may begin exactly when another ends.
     */
    private function ensureNoConflict(VisitData $data, ?Device $device, int $minutes, ?int $ignoreVisitId = null): void
    {
        if ($data->masterId !== null) {
            $busy = $this->firstOverlapping('master_id', $data->masterId, $data->startsAtUtc, $minutes, $ignoreVisitId);

            if ($busy !== null) {
                $this->failBusy('Мастер уже занят', $busy);
            }
        }

        if ($device !== null) {
            $busy = $this->firstOverlapping('device_id', $device->id, $data->startsAtUtc, $minutes, $ignoreVisitId);

            if ($busy !== null) {
                $this->failBusy("Аппарат «{$device->name}» уже занят", $busy);
            }
        }
    }

    /**
     * A locking read: under REPEATABLE READ it never misses a visit committed after the caller's transaction took
     * its snapshot. MySQL returns that visit; MariaDB with innodb_snapshot_isolation fails with error 1020 and
     * the transaction is restarted (App\Support\ConcurrencyErrorDetector). One resource and a bounded time range
     * per query, so that the (master_id, starts_at) and (device_id, starts_at) indexes keep the locked range small.
     */
    private function firstOverlapping(
        string $column,
        int $id,
        CarbonImmutable $startsAt,
        int $minutes,
        ?int $ignoreVisitId
    ): ?Visit {
        return Visit::query()
            ->where($column, $id)
            ->where('starts_at', '>', $startsAt->subMinutes(Service::MAX_DURATION_MINUTES))
            ->where('starts_at', '<', $startsAt->addMinutes($minutes))
            ->whereIn('visit_status', VisitStatus::occupying())
            ->when($ignoreVisitId !== null, static fn ($query) => $query->whereKeyNot($ignoreVisitId))
            ->orderBy('starts_at')
            ->lockForUpdate()
            ->get()
            ->first(static fn (Visit $visit): bool => $visit->endsAt()->gt($startsAt));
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

    private function syncPackageRedemption(Visit $visit, VisitData $data, bool $deduct, bool $justArrived): void
    {
        if ($deduct && $this->keepRedemption($visit, $data, $justArrived)) {
            return;
        }

        // Before this rule a procedure could also be taken from a visit in another status. That deduction stays while
        // the status does, but it gives no right to a new one.
        if ($deduct && $data->visitStatus !== VisitStatus::ARRIVED) {
            throw ValidationException::withMessages([
                'client_package_id' => ['Новое списание возможно только при статусе «Пришел». Оставьте прежний пакет или снимите отметку о списании.'],
            ]);
        }

        $this->revertRedemptionIfExists($visit, match (true) {
            $data->visitStatus !== VisitStatus::ARRIVED => 'Визит не состоялся или ещё не проведён',
            ! $deduct => 'Отметка о списании снята',
            default => 'В визите изменён пакет, клиент или услуга',
        });

        if (! $deduct) {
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

        $this->ensureVisitWithinTerm($package, $data->startsAtUtc);

        if ($package->remaining_procedures <= 0) {
            throw ValidationException::withMessages([
                'client_package_id' => ['В пакете закончились процедуры.'],
            ]);
        }

        if (! $package->covers($data->serviceId)) {
            throw ValidationException::withMessages([
                'client_package_id' => ['Пакет куплен на другую услугу. Выберите подходящий пакет или услугу.'],
            ]);
        }

        $this->ensureTimeNotRedeemed($package, $visit, $data->startsAtUtc);

        $package->remaining_procedures -= 1;
        if ($package->remaining_procedures === 0) {
            $package->status = PackageStatus::EXHAUSTED;
        }
        $package->save();

        $this->settleByPackage($visit);

        $redemption = PackageRedemption::query()->create([
            'client_package_id' => $package->id,
            'visit_id' => $visit->id,
            'procedures_deducted' => 1,
            'redeemed_at' => $data->startsAtUtc,
            'note' => 'Auto redemption on visit save',
            'covers_charge' => true,
        ]);
        PackageOperation::record($package, PackageOperation::DEDUCTED, null, $redemption, $this->serviceName($visit));
        Visit::query()->whereKey($visit->id)->increment('package_changes');
    }

    /**
     * The package pays for the visit, so there must be no money for the same visit. The visit row is locked, and a
     * payment locks it too before it is linked.
     */
    private function settleByPackage(Visit $visit): void
    {
        if (Payment::query()->where('visit_id', $visit->id)->lockForUpdate()->first(['id']) !== null) {
            throw ValidationException::withMessages([
                'client_package_id' => ['К визиту уже привязана оплата. Списать за него ещё и пакет нельзя.'],
            ]);
        }

        $visit->update(['payment_method' => PaymentMethod::PACKAGE]);
    }

    /**
     * From the start of the purchase day in the salon to expires_at. An old package has no purchase day, and none is
     * guessed for it.
     */
    private function ensureVisitWithinTerm(ClientPackage $package, CarbonImmutable $startsAt): void
    {
        $error = match (true) {
            $package->purchased_on !== null
                && $startsAt->setTimezone(CalendarService::TIMEZONE)->toDateString() < $package->purchased_on->toDateString() => 'Визит раньше даты покупки пакета.',
            $package->expires_at !== null && $startsAt->gt($package->expires_at) => 'Визит позже срока действия пакета.',
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['client_package_id' => [$error]]);
        }
    }

    /**
     * The same visit sent twice (a lost answer, two tabs) must not take a second procedure. The package is locked.
     */
    private function ensureTimeNotRedeemed(ClientPackage $package, Visit $visit, CarbonImmutable $startsAt): void
    {
        if (PackageRedemption::query()->where('client_package_id', $package->id)->where('visit_id', '!=', $visit->id)
            ->where('redeemed_at', $startsAt)->lockForUpdate()->first(['id']) !== null) {
            throw ValidationException::withMessages([
                'client_package_id' => ['По этому пакету уже списана процедура за визит в это же время. Проверьте историю списаний.'],
            ]);
        }
    }

    private function serviceName(Visit $visit): ?string
    {
        return Service::withTrashed()->whereKey($visit->service_id)->value('name');
    }

    /**
     * An edit of a visit that already took a procedure from the same package leaves the balance alone. A note or a
     * price can be corrected also when the package has expired or was canceled since; another time, service or status
     * needs a package that is not canceled and covers the visit.
     */
    private function keepRedemption(Visit $visit, VisitData $data, bool $justArrived): bool
    {
        $redemption = PackageRedemption::query()->where('visit_id', $visit->id)->lockForUpdate()->first();

        if ($redemption === null || $redemption->client_package_id !== $data->clientPackageId) {
            return false;
        }

        $package = ClientPackage::withTrashed()->whereKey($redemption->client_package_id)->lockForUpdate()->first();

        if ($package === null
            || $package->client_id !== $data->clientId
            || ($visit->wasChanged('service_id') && ! $package->covers($data->serviceId))) {
            return false;
        }

        $moved = $visit->wasChanged('starts_at');
        if ($moved || $justArrived || $visit->wasChanged('service_id')) {
            if ($package->status === PackageStatus::CANCELED) {
                throw ValidationException::withMessages(['client_package_id' => ['Пакет отменён. Снимите отметку о списании или отмену пакета.']]);
            }
            $this->ensureVisitWithinTerm($package, $data->startsAtUtc);
        }
        if ($moved) {
            $this->ensureTimeNotRedeemed($package, $visit, $data->startsAtUtc);
            $redemption->redeemed_at = $data->startsAtUtc;
        }
        if ($justArrived && ! $redemption->covers_charge) {
            // Taken before the client came, under the old rule. The visit is held now, so the new accounting applies.
            $this->settleByPackage($visit);
            $redemption->covers_charge = true;
        }
        if ($redemption->covers_charge && $visit->payment_method !== PaymentMethod::PACKAGE) {
            $visit->update(['payment_method' => PaymentMethod::PACKAGE]);
        }
        $redemption->save();

        return true;
    }

    private function revertRedemptionIfExists(Visit $visit, string $reason): void
    {
        $redemption = PackageRedemption::query()
            ->where('visit_id', $visit->id)
            ->lockForUpdate()
            ->first();

        if ($redemption === null) {
            return;
        }

        $package = ClientPackage::withTrashed()->whereKey($redemption->client_package_id)->lockForUpdate()->first();
        if ($package !== null) {
            $package->remaining_procedures = min(
                $package->total_procedures,
                $package->remaining_procedures + $redemption->procedures_deducted
            );

            if ($package->status === PackageStatus::EXHAUSTED && $package->remaining_procedures > 0) {
                $package->status = PackageStatus::ACTIVE;
            }

            $package->save();
            // The visit may name another service by now: the log keeps the one of the deduction.
            $serviceName = PackageOperation::query()->where('package_redemption_id', $redemption->id)
                ->where('type', PackageOperation::DEDUCTED)->value('service_name')
                ?? Service::withTrashed()->whereKey($visit->getPrevious()['service_id'] ?? $visit->service_id)->value('name');
            PackageOperation::record($package, PackageOperation::RETURNED, $reason, $redemption, $serviceName);
        }

        $redemption->delete();
        Visit::query()->whereKey($visit->id)->increment('package_changes');
    }

    /**
     * All visit writers obtain the affected client row(s), ordered by id, before the visit row.
     * Archive and profile writes share these client locks. A historical reassign locks both clients.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Client>
     */
    private function lockClients(array $ids): Collection
    {
        return Client::withTrashed()->whereKey(array_values(array_unique($ids)))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    private function ensureClientActive(?Client $client): void
    {
        if ($client === null || $client->trashed()) {
            throw ValidationException::withMessages(['client_id' => ['Клиент архивирован или недоступен. Выберите активного клиента.']]);
        }
    }

    /** Caller holds the client lock. Use a locking read to see the latest committed visits, even in an older transaction snapshot. */
    private function refreshClientLastVisit(int $clientId): void
    {
        $lastVisit = Visit::query()
            ->where('client_id', $clientId)
            ->where('visit_status', VisitStatus::ARRIVED->value)
            ->orderByDesc('starts_at')->orderByDesc('id')
            ->lockForUpdate()->first(['starts_at']);

        Client::withTrashed()->whereKey($clientId)->update(['last_visit_at' => $lastVisit?->starts_at]);
    }
}
