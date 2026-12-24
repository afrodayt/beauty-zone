<?php

use App\Services\Site\SiteInquiryService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\RaceDatabase;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
RaceDatabase::connect();
[, $waiterId, $input, $marker] = $argv;
DB::transaction(function () use ($waiterId, $input, $marker): void {
    $payload = json_decode(base64_decode($input), true, flags: JSON_THROW_ON_ERROR);
    app(SiteInquiryService::class)->submit($payload);
    echo "ACCEPTED\n";
    file_put_contents($marker, 'locked');
    $deadline = microtime(true) + 15;
    // Prove the other connection really attempts a statement while our write remains uncommitted.
    for ($busy = 0; $busy < 10; usleep(50_000)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Second request did not wait for the first transaction.');
        }
        $waiter = DB::selectOne('select COMMAND as command from information_schema.PROCESSLIST where ID = ?', [$waiterId]);
        $busy = in_array($waiter?->command, ['Query', 'Execute'], true) ? $busy + 1 : 0;
    }
    echo "WAITED\n";
});
echo "COMMITTED\n";
