<?php

namespace App\Http\Controllers;

use App\Services\Site\SeoPages;
use App\Services\Site\SiteIndexing;
use Illuminate\Http\Response;

/**
 * robots.txt and sitemap.xml. Closed unless indexing is explicitly allowed (SiteIndexing).
 */
class SeoController extends Controller
{
    public function robots(SiteIndexing $indexing): Response
    {
        // The admin is not listed when open: it needs a login and answers "noindex", which a crawler must be able to read.
        $lines = $indexing->isAllowed()
            ? ['User-agent: *', 'Disallow:', '', 'Sitemap: '.$indexing->url('/sitemap.xml')]
            : ['User-agent: *', 'Disallow: /'];

        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function sitemap(SiteIndexing $indexing): Response
    {
        abort_unless($indexing->isAllowed(), 404);

        // No lastmod: the site does not know when a page's content really changed.
        $urls = array_map(
            static fn (string $url): string => '  <url><loc>'.htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8')."</loc></url>\n",
            app(SeoPages::class)->sitemapUrls($indexing),
        );

        return response(
            '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n".implode('', $urls)."</urlset>\n",
            200,
            ['Content-Type' => 'application/xml; charset=UTF-8'],
        );
    }
}
