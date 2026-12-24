<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * Until both shop migrations have run, the shop answers 503 (admin: with an explanation) and saves nothing.
 * The rest of the site does not use these tables.
 */
class EnsureShopTables
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! self::tablesExist()) {
            abort_unless($request->is('api/admin/*'), 503);

            return response()->json([
                'code' => 'shop_unavailable',
                'message' => 'Раздел товаров пока недоступен: в базе нет его таблиц (нужны миграции shop_tables и shop_stock_adjustments). Ничего не сохранено.',
            ], 503)->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }

    public static function tablesExist(): bool
    {
        // The last table created; it refers to the others.
        return Schema::hasTable('shop_stock_adjustments');
    }
}
