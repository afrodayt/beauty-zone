<?php

use App\Services\Shop\ReservationRequests;
use App\Services\Shop\ReservationWorkflow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\ShopRaceDatabase;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
ShopRaceDatabase::connect();

[, $waiterId, $encoded, $readyPath, $operation] = $argv;
$payload = json_decode(base64_decode($encoded), true, flags: JSON_THROW_ON_ERROR);
DB::transaction(function () use ($waiterId, $payload, $readyPath, $operation): void {
    if ($operation === 'confirm') {
        app(ReservationWorkflow::class)->confirm($payload['id'], $payload['price_cents'], null);
    } elseif ($operation === 'request') {
        app(ReservationRequests::class)->submit($payload);
    } else {
        throw new RuntimeException('Unknown test operation.');
    }
    file_put_contents($readyPath, $operation);
    echo "SAVED\n";
    // Wait until the other connection genuinely waits on the product row.
    $deadline = microtime(true) + 15;
    for ($busy = 0; $busy < 10; usleep(50_000)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('The other request did not wait for the lock.');
        }
        $waiter = DB::selectOne('SELECT COMMAND AS command FROM information_schema.PROCESSLIST WHERE ID = ?', [$waiterId]);
        $busy = in_array($waiter?->command, ['Query', 'Execute'], true) ? $busy + 1 : 0;
    }
    echo "WAITED\n";
});
echo "COMMITTED\n";
