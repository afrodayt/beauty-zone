<?php

/*
 * Worker of SeoEnvironmentTest: starts the application from the process environment, as a web request does.
 *
 * "cache": writes the config cache (to APP_CONFIG_CACHE). Otherwise prints the answers for search engines as JSON.
 */

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
// Only the variables given by the test, not the developer's .env.
$app->loadEnvironmentFrom('.env.seo-cold-start-none');

if (($argv[1] ?? '') === 'cache') {
    exit($app->make(ConsoleKernel::class)->call('config:cache'));
}

$answers = [];
foreach (['/robots.txt', '/sitemap.xml', '/sluzby/neexistuje'] as $path) {
    $response = $app->make(HttpKernel::class)->handle(Request::create('http://localhost'.$path));
    $answers[$path] = [
        'status' => $response->getStatusCode(),
        'robots' => $response->headers->get('X-Robots-Tag'),
        'body' => $response->isOk() ? $response->getContent() : null,
    ];
}

echo json_encode(['cached' => $app->configurationIsCached(), 'answers' => $answers], JSON_THROW_ON_ERROR);
