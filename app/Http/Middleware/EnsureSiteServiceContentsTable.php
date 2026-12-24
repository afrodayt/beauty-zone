<?php

namespace App\Http\Middleware;

use App\Models\SiteServiceContent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The description editor needs the site_service_contents table. Until its migration has run, every
 * editor request is refused and nothing is saved; the public site shows the texts from the config.
 */
class EnsureSiteServiceContentsTable
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! SiteServiceContent::tableExists()) {
            return response()->json([
                'code' => 'site_service_contents_unavailable',
                'message' => 'Редактор описаний пока недоступен: в базе нет таблицы описаний (нужна миграция site_service_contents). '
                    .'Изменения не сохранены. Сайт сейчас показывает исходные тексты.',
            ], 503)->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }
}
