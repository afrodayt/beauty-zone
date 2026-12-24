<?php

namespace App\Http\Middleware;

use App\Models\SiteSeoText;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The SEO editor needs the site_seo_texts table. Until its migration has run, every editor request
 * is refused and nothing is saved; the public site shows the default titles and descriptions.
 */
class EnsureSiteSeoTextsTable
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! SiteSeoText::tableExists()) {
            return response()->json([
                'code' => 'site_seo_texts_unavailable',
                'message' => 'Редактор SEO пока недоступен: в базе нет таблицы SEO-текстов (нужна миграция site_seo_texts). '
                    .'Изменения не сохранены. Сайт сейчас показывает стандартные заголовки и описания.',
            ], 503)->header('Cache-Control', 'no-store, private');
        }

        return $next($request);
    }
}
