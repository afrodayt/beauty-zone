<?php

/*
|--------------------------------------------------------------------------
| Search engines (public site)
|--------------------------------------------------------------------------
|
| The site may be indexed only when all three are true (App\Services\Site\SiteIndexing):
| APP_ENV=production, SEO_INDEXING_ENABLED=true and a valid SEO_CANONICAL_ORIGIN.
| APP_ENV must be set explicitly: Laravel's own default ("production" when it is missing) does not count.
| Otherwise every page is "noindex", robots.txt disallows everything and there is no sitemap.
|
*/

return [

    // No default on purpose. Read here, not at runtime, so that it is kept by config:cache.
    'explicit_production' => env('APP_ENV') === 'production',

    'indexing_enabled' => env('SEO_INDEXING_ENABLED', false),

    // "https://" and the public domain only, e.g. https://www.domena.sk (an IDN domain in its xn-- form).
    // Never derived from the request or APP_URL; empty or invalid: no canonical, no absolute URLs.
    'canonical_origin' => env('SEO_CANONICAL_ORIGIN'),

    // Structured data (JSON-LD): only what the footer of every page already shows, confirmed by the client
    // on 2026-12-21. Keep equal to "contact" in resources/js/components/site/pageData.js (SeoPublicTest checks it).
    // No opening hours, ratings, prices or e-mail: they are not confirmed.
    'salon' => [
        'name' => 'Beauty Zone',
        'street' => 'Námestie svätého Egídia 18/41',
        'postal_code' => '058 01',
        'city' => 'Poprad',
        'country' => 'SK',
        'phone' => '+421949491147',
    ],

];
