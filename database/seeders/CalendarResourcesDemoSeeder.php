<?php

namespace Database\Seeders;

use App\DTO\Admin\VisitData;
use App\Enums\ClientStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Models\Client;
use App\Models\Device;
use App\Models\Service;
use App\Models\User;
use App\Models\Visit;
use App\Services\Admin\CalendarService;
use App\Services\Admin\VisitService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Synthetic data for the shared laser scenario: two test masters, one laser, brows without a device,
 * Endospheres with its own device. Local/testing only, never part of DatabaseSeeder. Run explicitly:
 *
 *   php artisan db:seed --class=CalendarResourcesDemoSeeder
 *
 * Repeated runs add nothing. The masters get random passwords, so nobody can sign in as them.
 */
class CalendarResourcesDemoSeeder extends Seeder
{
    public function run(VisitService $visits): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('CalendarResourcesDemoSeeder is allowed only in the local and testing environments.');
        }

        DB::transaction(function () use ($visits): void {
            $masters = array_map(static fn (int $number): User => User::query()->firstOrCreate(
                ['email' => "test-master-{$number}@example.test"],
                ['name' => "Тестовый мастер {$number}", 'password' => Str::random(40), 'role' => UserRole::MASTER->value]
            ), [1, 2]);

            $laserDevice = $this->device('Тестовый лазер');
            $endospheresDevice = $this->device('Тестовый аппарат Endospheres');

            $laser = $this->service('test-laser', 'Тест: лазерная эпиляция', '#0d6efd', 60, $laserDevice);
            $brows = $this->service('test-brows', 'Тест: брови', '#fd7e14', 45, null);
            $endospheres = $this->service('test-endospheres', 'Тест: Endospheres', '#20c997', 60, $endospheresDevice);

            // Tomorrow, salon time. Each slot has its own client, which also identifies it on repeated runs.
            $day = CarbonImmutable::tomorrow(CalendarService::TIMEZONE);
            $slots = [
                [$masters[0], $laser, 10],
                [$masters[1], $brows, 10], // parallel with the laser: allowed
                [$masters[1], $laser, 11], // same laser right after the first visit: allowed
                [$masters[0], $endospheres, 11], // parallel with the laser on another device: allowed
            ];

            foreach ($slots as $index => [$master, $service, $hour]) {
                $number = $index + 1;
                $client = Client::query()->firstOrCreate(
                    ['phone' => "+42100000000{$number}"],
                    ['full_name' => "Тестовый клиент {$number}", 'status' => ClientStatus::NEW->value]
                );

                if (Visit::query()->where('client_id', $client->id)->where('service_id', $service->id)->exists()) {
                    continue;
                }

                $visits->create(VisitData::fromArray([
                    'client_id' => $client->id,
                    'service_id' => $service->id,
                    'master_id' => $master->id,
                    'zone' => 'Тест',
                    'starts_at' => $day->setTime($hour, 0)->toIso8601String(),
                    'price' => 0,
                    'payment_method' => PaymentMethod::CASH->value,
                    'visit_status' => VisitStatus::SCHEDULED->value,
                    'master_comment' => 'Демо-данные',
                ]));
            }
        });
    }

    private function device(string $name): Device
    {
        $device = Device::withTrashed()->firstOrCreate(['name' => $name], ['cost' => 0, 'note' => 'Демо-данные']);

        if ($device->trashed()) {
            $device->restore();
        }

        return $device;
    }

    private function service(string $code, string $name, string $color, int $minutes, ?Device $device): Service
    {
        $service = Service::withTrashed()->firstOrCreate(['code' => $code], [
            'name' => $name,
            'color' => $color,
            'duration_minutes' => $minutes,
            'base_price' => 0,
            'is_active' => true,
            'required_device_id' => $device?->id,
        ]);

        if ($service->trashed()) {
            $service->restore();
        }

        return $service;
    }
}
