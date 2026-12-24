<?php

namespace App\Http\Middleware;

use App\Services\Site\SiteIndexing;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "X-Robots-Tag: noindex" on every answer of the application, except the public pages listed here
 * once indexing is allowed (SiteIndexing). A new route is closed until it is added; an address that such
 * a route does not find (e.g. an unknown service) is closed too.
 */
class SetRobotsHeader
{
    private const PUBLIC_ROUTES = [
        'home', 'site.services', 'site.service', 'site.pricing', 'site.inquiry',
        'site.shop.index', 'site.shop.photo', 'seo.robots', 'seo.sitemap',
    ];

    public function __construct(private readonly SiteIndexing $indexing) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->routeIs(...self::PUBLIC_ROUTES) || $response->isNotFound() || ! $this->indexing->isAllowed()) {
            $response->headers->set('X-Robots-Tag', SiteIndexing::NOINDEX);
        }

        return $response;
    }
}
