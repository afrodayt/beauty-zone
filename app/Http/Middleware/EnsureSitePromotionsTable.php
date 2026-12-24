<?php

namespace App\Http\Middleware;

use App\Models\SitePrice;
use App\Models\SitePromotion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The promotions editor needs the site_prices and site_promotions tables. Until their migrations have run,
 * every request (read or save) is refused with a clear message and nothing is saved. The public site then
 * shows and accepts the regular prices (PromotionPricing).
 */
class EnsureSitePromotionsTable
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! SitePrice::tableExists() || ! SitePromotion::tableExists()) {
            return response()->json([
                'code' => 'site_promotions_unavailable',
                'message' => 'Раздел акций пока недоступен: в базе нет таблицы акций (нужна миграция site_promotions). '
                    .'Изменения не сохранены. Сайт показывает обычные цены.',
            ], 503)->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }
}
