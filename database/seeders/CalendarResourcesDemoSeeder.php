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
use App\Services\Admin\CalendarService;
use App\Services\Admin\VisitService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Synthetic data for the shared laser scenario: two test masters, one laser, brows without a device,
 * Endospheres with its own device. Never part of DatabaseSeeder.
 *
 * Writes only to a disposable database: SQLite in memory, or an SQLite file
 * storage/framework/testing/disposable-<name>.sqlite. Anything else is refused, whatever APP_ENV says.
 *
 *   php artisan db:seed --class=CalendarResourcesDemoSeeder
 *
 * All or nothing: with the whole demo set present it does nothing; if any demo name, e-mail, phone or code
 * is taken by something else, it stops before the first write. Existing records are never changed.
 * The masters get random passwords, so nobody can sign in as them.
 */
class CalendarResourcesDemoSeeder extends Seeder
{
    private const NOTE = 'Демо-данные CalendarResourcesDemoSeeder';

    private const MASTERS = [
        'test-master-1@example.test' => 'Тестовый мастер 1',
        'test-master-2@example.test' => 'Тестовый мастер 2',
    ];

    private const DEVICES = ['Тестовый лазер', 'Тестовый аппарат Endospheres'];

    private const SERVICES = [
        'test-laser' => 'Тест: лазерная эпиляция',
        'test-brows' => 'Тест: брови',
        'test-endospheres' => 'Тест: Endospheres',
    ];

    private const CLIENTS = [
        '+421000000001' => 'Тестовый клиент 1',
        '+421000000002' => 'Тестовый клиент 2',
        '+421000000003' => 'Тестовый клиент 3',
        '+421000000004' => 'Тестовый клиент 4',
    ];

    public function run(VisitService $visits): void
    {
        self::ensureDisposable(DB::connection());

        DB::transaction(function () use ($visits): void {
            if (! $this->alreadySeeded()) {
                $this->createAll($visits);
            }
        });
    }

    /**
     * Asks SQLite itself which files are open, so neither a config name nor a symlink can disguise another one.
     */
    public static function ensureDisposable(Connection $connection, string $seeder = 'CalendarResourcesDemoSeeder'): void
    {
        $refuse = static fn (string $what): never => throw new RuntimeException(
            "{$seeder} writes only to a disposable SQLite database, not to {$what}. Nothing was changed."
        );

        if (! app()->environment(['local', 'testing'])) {
            $refuse('the '.app()->environment().' environment');
        }

        if ($connection->getDriverName() !== 'sqlite') {
            $refuse('a '.$connection->getDriverName().' connection');
        }

        $directory = realpath(storage_path('framework/testing'));

        foreach ($connection->select('PRAGMA database_list', [], false) as $database) {
            // Empty for a database in memory.
            if ((string) $database->file === '') {
                continue;
            }

            $file = realpath($database->file);

            if ($file === false
                || $directory === false
                || dirname($file) !== $directory
                || preg_match('/^disposable-[A-Za-z0-9_-]+\.sqlite$/', basename($file)) !== 1) {
                $refuse('the file '.basename($database->file));
            }
        }
    }

    private function alreadySeeded(): bool
    {
        $found = [
            ...$this->pairs(User::query()->whereIn('email', array_keys(self::MASTERS))->get(), 'email', 'name'),
            ...$this->pairs(Client::withTrashed()->whereIn('phone', array_keys(self::CLIENTS))->get(), 'phone', 'full_name'),
            ...$this->pairs(Service::withTrashed()->whereIn('code', array_keys(self::SERVICES))->get(), 'code', 'name'),
            ...$this->pairs(Device::withTrashed()->whereIn('name', self::DEVICES)->get(), 'name', 'note'),
        ];

        if ($found === []) {
            return false;
        }

        $expected = [
            ...array_map(null, array_keys(self::MASTERS), array_values(self::MASTERS)),
            ...array_map(null, array_keys(self::CLIENTS), array_values(self::CLIENTS)),
            ...array_map(null, array_keys(self::SERVICES), array_values(self::SERVICES)),
            ...array_map(static fn (string $name): array => [$name, self::NOTE], self::DEVICES),
        ];
        sort($found);
        sort($expected);

        if ($found !== $expected) {
            throw new RuntimeException(
                'Some demo names, e-mails, phones or codes are already used by other or incomplete records. Nothing was changed.'
            );
        }

        return true;
    }

    /**
     * Deleted records count as foreign: restoring them would change existing data.
     *
     * @param  Collection<int, covariant \Illuminate\Database\Eloquent\Model>  $records
     * @return list<array{string, string|null}>
     */
    private function pairs(Collection $records, string $key, string $value): array
    {
        return $records
            ->map(static fn ($record): array => [
                (string) $record->{$key},
                $record->deleted_at === null ? $record->{$value} : null,
            ])
            ->values()
            ->all();
    }

    private function createAll(VisitService $visits): void
    {
        $masters = [];
        foreach (self::MASTERS as $email => $name) {
            $masters[] = User::query()->create([
                'email' => $email,
                'name' => $name,
                'password' => Str::random(40),
                'role' => UserRole::MASTER->value,
            ]);
        }

        [$laserDevice, $endospheresDevice] = array_map(
            static fn (string $name): Device => Device::query()->create(['name' => $name, 'cost' => 0, 'note' => self::NOTE]),
            self::DEVICES
        );

        $laser = $this->createService('test-laser', '#0d6efd', 60, $laserDevice);
        $brows = $this->createService('test-brows', '#fd7e14', 45, null);
        $endospheres = $this->createService('test-endospheres', '#20c997', 60, $endospheresDevice);

        // Tomorrow, salon time, one client per slot.
        $day = CarbonImmutable::tomorrow(CalendarService::TIMEZONE);
        $slots = [
            [$masters[0], $laser, 10],
            [$masters[1], $brows, 10], // parallel with the laser: allowed
            [$masters[1], $laser, 11], // same laser right after the first visit: allowed
            [$masters[0], $endospheres, 11], // parallel with the laser on another device: allowed
        ];

        foreach (array_keys(self::CLIENTS) as $index => $phone) {
            [$master, $service, $hour] = $slots[$index];
            $client = Client::query()->create([
                'phone' => $phone,
                'full_name' => self::CLIENTS[$phone],
                'status' => ClientStatus::NEW->value,
            ]);

            $visits->create(VisitData::fromArray([
                'client_id' => $client->id,
                'service_id' => $service->id,
                'master_id' => $master->id,
                'zone' => 'Тест',
                'starts_at' => $day->setTime($hour, 0)->toIso8601String(),
                'price' => 0,
                'payment_method' => PaymentMethod::CASH->value,
                'visit_status' => VisitStatus::SCHEDULED->value,
                'master_comment' => self::NOTE,
            ]));
        }
    }

    private function createService(string $code, string $color, int $minutes, ?Device $device): Service
    {
        return Service::query()->create([
            'code' => $code,
            'name' => self::SERVICES[$code],
            'color' => $color,
            'duration_minutes' => $minutes,
            'base_price' => 0,
            'is_active' => true,
            'required_device_id' => $device?->id,
        ]);
    }
}
