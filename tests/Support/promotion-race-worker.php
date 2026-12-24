<?php

/*
 * The other request of SitePromotionRaceTest, in a process and a connection of its own: does its change and commits
 * only after the test's connection is seen waiting for the lock.
 *
 * Arguments: connection id of the test, payload as base64 JSON, readiness marker, operation.
 */

use App\Models\SitePrice;
use App\Services\Admin\SitePromotionService;
use App\Services\Site\SiteInquiryService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\RaceDatabase;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
RaceDatabase::connect();

[, $waiterId, $encoded, $marker, $operation] = $argv;
$payload = json_decode(base64_decode($encoded), true, flags: JSON_THROW_ON_ERROR);

DB::transaction(function () use ($waiterId, $payload, $marker, $operation): void {
    match ($operation) {
        'create' => app(SitePromotionService::class)->create($payload['price_id'], $payload['data'], $payload['key']),
        'disable' => app(SitePromotionService::class)->setEnabled($payload['id'], false, 1),
        // The same statement as the price editor's save.
        'price' => SitePrice::query()->whereKey($payload['price_id'])->increment('lock_version', 1, $payload['set']),
        'inquiry' => app(SiteInquiryService::class)->submit($payload),
    };
    file_put_contents($marker, $operation);
    echo "SAVED\n";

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
