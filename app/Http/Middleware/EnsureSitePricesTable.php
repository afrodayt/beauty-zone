<?php

namespace App\Http\Middleware;

use App\Models\SitePrice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin price editor needs the site_prices table. Until its migration has run, every editor
 * request (read or save) is refused with a clear message and nothing is saved; the public site
 * meanwhile shows the price list from the config.
 */
class EnsureSitePricesTable
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! SitePrice::tableExists()) {
            return response()->json([
                'code' => 'site_prices_unavailable',
                'message' => 'Редактор цен пока недоступен: в базе нет таблицы цен (нужна миграция site_prices). '
                    .'Изменения не сохранены. Сайт сейчас показывает прайс из конфигурации.',
            ], 503)->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }
}
