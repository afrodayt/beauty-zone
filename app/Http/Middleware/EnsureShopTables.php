<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * Until the shop migration has run, the shop answers 503 (admin: with an explanation) and saves nothing.
 * The rest of the site does not use these tables.
 */
class EnsureShopTables
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Schema::hasTable('shop_products') || ! Schema::hasTable('shop_reservations')) {
            abort_unless($request->is('api/admin/*'), 503);

            return response()->json([
                'code' => 'shop_unavailable',
                'message' => 'Раздел товаров пока недоступен: в базе нет его таблиц (нужна миграция shop_tables). Ничего не сохранено.',
            ], 503)->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }
}
