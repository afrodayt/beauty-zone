<?php

/*
 * The other administrator of VisitRaceTest, in a process and a connection of their own: books a visit and commits
 * only after the test's connection is seen waiting for the lock.
 *
 * Arguments: connection id of the test, visit as base64 JSON, readiness marker.
 */

use App\DTO\Admin\VisitData;
use App\Services\Admin\VisitService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\RaceDatabase;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
RaceDatabase::connect();

[, $waiterId, $visit, $readyPath] = $argv;

DB::transaction(function () use ($waiterId, $visit, $readyPath): void {
    app(VisitService::class)->create(VisitData::fromArray(json_decode(base64_decode($visit), true, flags: JSON_THROW_ON_ERROR)));
    echo "BOOKED\n";
    file_put_contents($readyPath, 'booked');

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
