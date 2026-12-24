<?php

use App\Http\Middleware\SetRobotsHeader;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Railway terminates TLS on proxy level, so Laravel must trust forwarded HTTPS headers.
        $middleware->trustProxies(at: '*');

        // Outermost, so that error pages and redirects get the header too.
        $middleware->prepend(SetRobotsHeader::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A deadlock or a stale snapshot that outlived the retries: the request lost a race, it is not a fault.
        // Still reported to the log.
        $exceptions->render(function (PDOException $e, Request $request): ?JsonResponse {
            if (! $request->is('api/admin/*') || ! app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($e)) {
                return null;
            }

            return response()->json([
                'code' => 'concurrent_update',
                'message' => 'Эти данные одновременно изменяет другой пользователь. Запрос не выполнен, повторите попытку.',
            ], 409);
        });
    })->create();
