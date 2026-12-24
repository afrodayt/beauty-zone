<?php

/*
 * The other administrator of VisitRaceTest, in a process and a connection of their own: books a visit or sets a schedule and commits
 * only after the test's connection is seen waiting for the lock.
 *
 * Arguments: connection id of the test, visit as base64 JSON, readiness marker, optional operation.
 */

use App\DTO\Admin\VisitData;
use App\Models\User;
use App\Services\Admin\MasterScheduleService;
use App\Services\Admin\VisitService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\RaceDatabase;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
RaceDatabase::connect();

[, $waiterId, $visit, $readyPath] = $argv;

$operation = $argv[4] ?? 'book';
DB::transaction(function () use ($waiterId, $visit, $readyPath, $operation): void {
    $payload = json_decode(base64_decode($visit), true, flags: JSON_THROW_ON_ERROR);
    if ($operation === 'schedule') {
        $master = User::query()->findOrFail($payload['master_id']);
        app(MasterScheduleService::class)->update($master, array_fill(0, 7, null), [], $master->schedule_version);
        echo "SCHEDULED\n";
    } else {
        app(VisitService::class)->create(VisitData::fromArray($payload));
        echo "BOOKED\n";
    }
    file_put_contents($readyPath, $operation);

    // Half a second inside one statement: these queries are instant unless they wait for a lock.
    $deadline = microtime(true) + 15;
    for ($busy = 0; $busy < 10; usleep(50_000)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('The test never waited for the lock.');
        }

        $waiter = DB::selectOne('select COMMAND as command from information_schema.PROCESSLIST where ID = ?', [$waiterId]);
        $busy = in_array($waiter?->command, ['Query', 'Execute'], true) ? $busy + 1 : 0;
    }
    echo "WAITED\n";
});

echo "COMMITTED\n";
