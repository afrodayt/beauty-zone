<?php

namespace App\Services\Admin;

use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MasterBookingService
{
    /**
     * @param  list<int>  $serviceIds
     * @return array{user: User, conflict: bool}
     */
    public function update(User $user, bool $isBookable, bool $allServices, array $serviceIds, int $version): array
    {
        sort($serviceIds, SORT_NUMERIC);

        // A booking takes a service shared lock and then a user exclusive lock. Take the
        // same locks in the same order here, so neither booking nor qualification changes
        // can pass the validation based on a snapshot that the other has already invalidated.
        return DB::transaction(function () use ($user, $isBookable, $allServices, $serviceIds, $version): array {
            $services = Service::withTrashed()->whereKey($serviceIds)->orderBy('id')->sharedLock()->get()->keyBy('id');
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($current->booking_version !== $version) {
                return ['user' => $current, 'conflict' => true];
            }

            if ($allServices && $serviceIds !== []) {
                throw ValidationException::withMessages(['service_ids' => ['Для режима «Все услуги» отдельный список не нужен.']]);
            }

            $previous = $current->qualified_service_ids ?? [];
            $activeCount = 0;
            foreach ($serviceIds as $id) {
                $service = $services->get($id);
                if ($service === null) {
                    throw ValidationException::withMessages(['service_ids' => ['Выбранная услуга не найдена.']]);
                }
                if (! $service->is_active || $service->trashed()) {
                    // Preserve old qualifications of a now inactive service only if they were
                    // already selected. They do not make a new booking permissible.
                    if (! in_array($id, $previous, true)) {
                        throw ValidationException::withMessages(['service_ids' => ['Отключённые или архивные услуги нельзя назначать мастеру.']]);
                    }
                } else {
                    $activeCount++;
                }
            }

            if ($isBookable && ! $allServices && $activeCount === 0) {
                throw ValidationException::withMessages(['service_ids' => ['Выберите хотя бы одну активную услугу для доступного мастера.']]);
            }

            $current->is_bookable = $isBookable;
            $current->all_services = $allServices;
            $current->qualified_service_ids = $allServices ? [] : $serviceIds;
            $current->booking_version++;
            $current->save();

            return ['user' => $current, 'conflict' => false];
        }, 3);
    }
}
