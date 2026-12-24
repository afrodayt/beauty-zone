<?php

namespace App\Services\Site;

use App\Http\Middleware\EnsureShopTables;
use App\Models\ShopProduct;
use App\Models\SiteSeoText;

/**
 * Every public page a search engine may show: its path, default Slovak title and description, and the ones
 * saved in the admin. The single list for the page heads, the SEO editor and the sitemap.
 *
 * Service pages follow the catalog, so a service removed from it disappears here too.
 */
final class SeoPages
{
    private const SITE_NAME = 'Beauty Zone Poprad';

    private const DEFAULT_IMAGE = '/images/beautyzone/hero-portrait-v3.webp';

    /** @var array<string, array{key: string, name: string, path: string, title: string, description: string, image: string, service: ?array<string, mixed>}> */
    private array $pages = [];

    public function __construct(ServiceCatalog $catalog)
    {
        $this->add('home', 'Главная', route('home', absolute: false),
            'Beauty Zone Poprad | Estetická starostlivosť o tvár a telo',
            'Beauty Zone v Poprade: laserová epilácia, ošetrenia tváre a tela, úprava obočia a permanentný make-up na jednom mieste.');
        $this->add('services', 'Каталог услуг', route('site.services', absolute: false),
            'Služby | '.self::SITE_NAME,
            'Služby Beauty Zone v Poprade: epilácia, ošetrenia tváre a tela, obočie a permanentný make-up.');
        $this->add('pricing', 'Прайс', route('site.pricing', absolute: false),
            'Cenník | '.self::SITE_NAME,
            'Cenník služieb Beauty Zone v Poprade.');
        $this->add('inquiry', 'Заявка', route('site.inquiry', absolute: false),
            'Objednať sa | '.self::SITE_NAME,
            'Nechajte nám kontakt a termín v Beauty Zone v Poprade dohodneme telefonicky.');
        $this->add('shop', 'Косметика', route('site.shop.index', absolute: false),
            'Kozmetika | '.self::SITE_NAME,
            'Kozmetika v salóne Beauty Zone v Poprade s nezáväznou rezerváciou na osobný odber. Nákup a platba iba v salóne.');

        foreach ($catalog->publicCatalog()['services'] as $service) {
            // The stable id, not the slug: a saved text survives a change of the address.
            $this->add(self::serviceKey($service['id']), $service['name'], $service['url'],
                $service['name'].' | '.self::SITE_NAME, $service['summary'], $service['image'], $service);
        }
    }

    public static function serviceKey(string $serviceId): string
    {
        return 'service-'.$serviceId;
    }

    /**
     * Pages with their default texts, by key.
     *
     * @return array<string, array{key: string, name: string, path: string, title: string, description: string, image: string, service: ?array<string, mixed>}>
     */
    public function all(): array
    {
        return $this->pages;
    }

    /**
     * Data of partials/seo-head.blade.php: the saved texts, or the default one for each that is missing.
     *
     * @return array<string, mixed>
     */
    public function head(string $key): array
    {
        $page = $this->pages[$key];
        $saved = SiteSeoText::tableExists() ? SiteSeoText::query()->find($key) : null;
        $indexing = app(SiteIndexing::class);

        $title = self::usable($saved?->title, SiteSeoText::TITLE_MAX) ?? $page['title'];
        $description = self::usable($saved?->description, SiteSeoText::DESCRIPTION_MAX) ?? $page['description'];

        return [
            'title' => $title,
            'description' => $description,
            'siteName' => self::SITE_NAME,
            // Null without a trusted origin: the tags are then left out rather than guessed.
            'canonical' => $indexing->url($page['path']),
            'image' => $indexing->url($page['image']),
            'robots' => $indexing->isAllowed() ? null : SiteIndexing::NOINDEX,
            'structuredData' => match (true) {
                $key === 'home' => ['@context' => 'https://schema.org', ...$this->salon($indexing)],
                $page['service'] !== null => ['@context' => 'https://schema.org', ...$this->service($page, $indexing)],
                default => null,
            },
        ];
    }

    /**
     * Absolute URLs for the sitemap: pages that answer 200 and have something to show. Needs a trusted origin.
     *
     * @return list<string>
     */
    public function sitemapUrls(SiteIndexing $indexing): array
    {
        $pages = $this->pages;

        // Without its tables the showcase answers 503; without published products it is an empty page.
        if (! EnsureShopTables::tablesExist() || ShopProduct::query()->where('is_published', true)->doesntExist()) {
            unset($pages['shop']);
        }

        return array_values(array_filter(array_map(
            static fn (array $page): ?string => $indexing->url($page['path']),
            $pages,
        )));
    }

    /**
     * @param  array<string, mixed>|null  $service
     */
    private function add(string $key, string $name, string $path, string $title, string $description, string $image = self::DEFAULT_IMAGE, ?array $service = null): void
    {
        $this->pages[$key] = compact('key', 'name', 'path', 'title', 'description', 'image', 'service');
    }

    private static function usable(?string $text, int $max): ?string
    {
        return $text !== null && trim($text) !== '' && mb_strlen($text) <= $max ? $text : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function salon(SiteIndexing $indexing): array
    {
        $salon = config('seo.salon');
        $url = $indexing->url('/');

        return [
            '@type' => 'BeautySalon',
            ...($url === null ? [] : ['@id' => $url.'#salon', 'url' => $url]),
            'name' => $salon['name'],
            'telephone' => $salon['phone'],
            'address' => [
                '@type' => 'PostalAddress',
                'streetAddress' => $salon['street'],
                'postalCode' => $salon['postal_code'],
                'addressLocality' => $salon['city'],
                'addressCountry' => $salon['country'],
            ],
        ];
    }

    /**
     * What the service page itself shows. No prices, ratings or results.
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private function service(array $page, SiteIndexing $indexing): array
    {
        $url = $indexing->url($page['path']);

        return [
            '@type' => 'Service',
            ...($url === null ? [] : ['url' => $url]),
            'name' => $page['service']['name'],
            'description' => $page['service']['summary'],
            'provider' => $this->salon($indexing),
        ];
    }
}
