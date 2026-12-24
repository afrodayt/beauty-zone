<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Middleware\EnsureShopTables;
use App\Models\ShopProduct;
use App\Models\SiteSeoText;
use App\Models\SiteServiceContent;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesShop;
use Tests\TestCase;

/**
 * What search engines get: page heads, structured data, robots.txt, sitemap.xml and "noindex".
 * Synthetic data and a made-up domain only.
 */
class SeoPublicTest extends TestCase
{
    use RefreshDatabase;
    use UsesShop;

    private const ORIGIN = 'https://www.salon-skuska.sk';

    private const STATIC_PAGES = ['/', '/sluzby', '/cennik', '/objednavka', '/kozmetika'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_every_public_page_has_one_complete_slovak_head(): void
    {
        $this->openToSearchEngines();
        $titles = [];

        foreach ($this->publicPaths() as $path) {
            $head = $this->headOf($path);

            $this->assertSame(1, $head->query('//title')->length, $path);
            foreach (['//meta[@name="description"]', '//link[@rel="canonical"]', '//meta[@property="og:title"]', '//meta[@property="og:url"]', '//meta[@property="og:image"]'] as $tag) {
                $this->assertSame(1, $head->query($tag)->length, "{$path}: {$tag}");
            }
            $this->assertSame(0, $head->query('//meta[@name="robots"]')->length, $path);
            $this->assertNotSame('', $this->content($head, '//meta[@name="description"]/@content'));
            $this->assertSame(self::ORIGIN.$path, $this->content($head, '//link[@rel="canonical"]/@href'));

            // The image exists.
            $image = $this->content($head, '//meta[@property="og:image"]/@content');
            $this->assertStringStartsWith(self::ORIGIN.'/images/', $image);
            $this->assertFileExists(public_path(substr($image, strlen(self::ORIGIN))));

            $titles[] = $this->content($head, '//title');
        }

        $this->assertCount(14, array_unique($titles));
        $this->assertContains('Laserová epilácia | Beauty Zone Poprad', $titles);
        $this->assertContains('Farbenie a úprava obočia | Beauty Zone Poprad', $titles);
    }

    public function test_the_canonical_ignores_the_host_and_the_query(): void
    {
        $this->openToSearchEngines();

        $headers = ['Host' => 'evil.example', 'X-Forwarded-Host' => 'evil.example'];
        foreach ([
            '/objednavka?sluzba=hifu-lifting&polozka=x' => '/objednavka',
            '/?utm_source=x' => '/',
            'http://evil.example/sluzby/peelingy?a=%22%3E' => '/sluzby/peelingy',
        ] as $url => $path) {
            $response = $this->get($url, $headers)->assertOk();
            $response->assertSee('<link rel="canonical" href="'.self::ORIGIN.$path.'">', false);
            $response->assertSee('<meta property="og:url" content="'.self::ORIGIN.$path.'">', false);
        }
    }

    public function test_saved_texts_replace_the_defaults_and_are_escaped(): void
    {
        $html = '"><script>alert(1)</script></title>\'& Žltý kôň';
        SiteSeoText::query()->create(['page' => 'home', 'title' => $html, 'description' => $html]);
        SiteSeoText::query()->create(['page' => 'service-hifu', 'title' => 'HIFU v Poprade']);

        $response = $this->get('/')->assertDontSee('<script>alert(1)', false);
        $head = $this->xpath($response->getContent());
        $this->assertSame($html, $this->content($head, '//title'));
        foreach (['@name="description"', '@property="og:title"', '@property="og:description"'] as $attribute) {
            $this->assertSame($html, $this->content($head, "//meta[{$attribute}]/@content"));
        }

        // Each missing text has its own fallback: the description follows the service text of the admin.
        SiteServiceContent::query()->create(['service_id' => 'hifu', 'summary' => 'Text zo služby </script><b>.']);
        $response = $this->get('/sluzby/hifu-lifting')->assertDontSee('</script><b>', false);
        $head = $this->xpath($response->getContent());
        $this->assertSame('HIFU v Poprade', $this->content($head, '//title'));
        $this->assertSame('Text zo služby </script><b>.', $this->content($head, '//meta[@name="description"]/@content'));
        $this->assertSame('Text zo služby </script><b>.', $this->structuredData($head)['description']);
    }

    public function test_unusable_saved_texts_and_a_missing_table_fall_back_to_the_defaults(): void
    {
        $default = '<title>Cenník | Beauty Zone Poprad</title>';
        SiteSeoText::query()->create(['page' => 'pricing', 'title' => ' ', 'description' => '']);
        $this->get('/cennik')->assertOk()->assertSee($default, false)
            ->assertSee('<meta name="description" content="Cenník služieb Beauty Zone v Poprade.">', false);

        Schema::drop('site_seo_texts');
        foreach ($this->publicPaths() as $path) {
            $this->get($path)->assertOk();
        }
        $this->get('/cennik')->assertSee($default, false);
    }

    public function test_structured_data_repeats_only_what_the_footer_shows(): void
    {
        $this->openToSearchEngines();

        $salon = $this->structuredData($this->headOf('/'));
        $this->assertSame([
            '@context' => 'https://schema.org',
            '@type' => 'BeautySalon',
            '@id' => self::ORIGIN.'/#salon',
            'url' => self::ORIGIN.'/',
            'name' => 'Beauty Zone',
            'telephone' => '+421949491147',
            'address' => [
                '@type' => 'PostalAddress',
                'streetAddress' => 'Námestie svätého Egídia 18/41',
                'postalCode' => '058 01',
                'addressLocality' => 'Poprad',
                'addressCountry' => 'SK',
            ],
        ], $salon);

        // The same contact is written in the footer's source.
        $source = file_get_contents(resource_path('js/components/site/pageData.js'));
        $this->assertStringContainsString('name: "'.$salon['name'].'"', $source);
        $this->assertStringContainsString('street: "'.$salon['address']['streetAddress'].'"', $source);
        $this->assertStringContainsString('city: "'.$salon['address']['postalCode'].' '.$salon['address']['addressLocality'].'"', $source);
        $this->assertStringContainsString('phoneHref: "tel:'.$salon['telephone'].'"', $source);

        $service = $this->structuredData($this->headOf('/sluzby/hifu-lifting'));
        $this->assertSame(['@context', '@type', 'url', 'name', 'description', 'provider'], array_keys($service));
        $this->assertSame('Service', $service['@type']);
        $this->assertSame('HIFU lifting', $service['name']);
        $this->assertSame(array_diff_key($salon, ['@context' => 1]), $service['provider']);

        $this->assertSame(0, $this->headOf('/cennik')->query('//script[@type="application/ld+json"]')->length);
    }

    public function test_an_open_site_has_robots_and_a_sitemap_of_real_pages(): void
    {
        $this->openToSearchEngines();
        $this->product(['is_published' => false]);

        $robots = $this->get('/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->assertSame("User-agent: *\nDisallow:\n\nSitemap: ".self::ORIGIN."/sitemap.xml\n", $robots->getContent());
        // No session: a database problem must not take robots.txt down.
        $this->assertSame([], $robots->headers->getCookies());

        // Only a hidden product: the showcase is empty, so it is not offered.
        $expected = array_map(fn (string $path): string => self::ORIGIN.$path, array_diff($this->publicPaths(), ['/kozmetika']));
        $this->assertEqualsCanonicalizing($expected, $this->sitemap());

        ShopProduct::query()->update(['is_published' => true]);
        $urls = $this->sitemap();
        $this->assertCount(14, $urls);
        $this->assertContains(self::ORIGIN.'/kozmetika', $urls);
        foreach ($urls as $url) {
            $response = $this->get(substr($url, strlen(self::ORIGIN)))->assertOk();
            $response->assertHeaderMissing('X-Robots-Tag')->assertSee('<link rel="canonical" href="'.$url.'">', false);
        }
    }

    public function test_the_sitemap_follows_the_catalog_and_survives_missing_shop_tables(): void
    {
        $this->openToSearchEngines();
        $catalog = config('site_catalog');
        $catalog['services'] = array_values(array_filter($catalog['services'], fn (array $service): bool => $service['id'] !== 'laser-epilation'));
        array_shift($catalog['categories']);
        config(['site_catalog' => $catalog]);
        Schema::drop('shop_stock_adjustments');
        $this->assertFalse(EnsureShopTables::tablesExist());

        $urls = $this->sitemap();
        $this->assertCount(12, $urls);
        $this->assertNotContains(self::ORIGIN.'/sluzby/laserova-epilacia', $urls);
        $this->get('/sluzby/laserova-epilacia')->assertNotFound();
        $this->assertNotContains(self::ORIGIN.'/kozmetika', $urls);
        $this->get('/kozmetika')->assertStatus(503);
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed, 2: mixed}>
     */
    public static function closedConfigurations(): iterable
    {
        foreach (['local', 'testing', 'dev', 'staging'] as $environment) {
            yield $environment => [$environment, true, self::ORIGIN];
        }
        yield 'production, not switched on' => ['production', false, self::ORIGIN];
        yield 'production, switch missing' => ['production', null, self::ORIGIN];
        yield 'production, unknown switch' => ['production', 'maybe', self::ORIGIN];
        yield 'production, no origin' => ['production', true, null];
        yield 'production, wrong origin' => ['production', true, 'http://www.salon-skuska.sk'];
    }

    #[DataProvider('closedConfigurations')]
    public function test_a_site_that_is_not_opened_is_closed_everywhere(string $environment, mixed $enabled, mixed $origin): void
    {
        $this->configure($environment, $enabled, $origin);

        $this->assertSame("User-agent: *\nDisallow: /\n", $this->get('/robots.txt')->assertOk()->getContent());
        $this->get('/sitemap.xml')->assertNotFound();
        foreach (self::STATIC_PAGES as $path) {
            $this->get($path)->assertOk()
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
        }
    }

    public function test_an_unknown_service_is_closed_on_an_open_site(): void
    {
        $this->openToSearchEngines();

        $this->get('/sluzby/neexistuje')->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/sluzby/hifu-lifting')->assertOk()->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_the_admin_and_service_endpoints_stay_closed_on_an_open_site(): void
    {
        $this->openToSearchEngines();
        $noindex = 'noindex, nofollow';
        $meta = '<meta name="robots" content="noindex, nofollow">';

        $this->get('/admin/login')->assertOk()->assertHeader('X-Robots-Tag', $noindex)->assertSee($meta, false);
        $this->get('/admin')->assertRedirect()->assertHeader('X-Robots-Tag', $noindex);
        $this->getJson('/api/admin/meta')->assertUnauthorized()->assertHeader('X-Robots-Tag', $noindex);
        $this->get('/objednavka/dostupnost')->assertHeader('X-Robots-Tag', $noindex);
        $this->get('/neexistuje')->assertNotFound()->assertHeader('X-Robots-Tag', $noindex);

        $this->actingAs($this->user(UserRole::ADMIN));
        $this->get('/admin')->assertOk()->assertHeader('X-Robots-Tag', $noindex)->assertSee($meta, false);
    }

    /**
     * @return iterable<string, array{0: mixed, 1: ?string}>
     */
    public static function origins(): iterable
    {
        yield 'plain' => ['https://salon-skuska.sk', 'https://salon-skuska.sk'];
        yield 'slash and case' => [' https://WWW.Salon-Skuska.sk/ ', 'https://www.salon-skuska.sk'];
        yield 'IDN' => ['https://xn--salnik-qta.sk', 'https://xn--salnik-qta.sk'];
        foreach ([
            null, '', true, [], 'salon-skuska.sk', '//salon-skuska.sk', 'http://salon-skuska.sk', 'javascript:alert(1)',
            'https://', 'https://localhost', 'https://beauty-zone.local', 'https://salon.test', 'https://www.example.com',
            'https://127.0.0.1', 'https://[::1]', 'https://salon-skuska.sk:8443', 'https://user:pass@salon-skuska.sk',
            'https://salon-skuska.sk/sk', 'https://salon-skuska.sk?x=1', 'https://salon-skuska.sk#x', 'https://-zle.sk',
            "https://salon-skuska.sk\n.evil.sk", 'https://salon-skuska.sk"><script>', 'https://salón.sk', 'https://sk',
        ] as $index => $invalid) {
            yield "invalid {$index}" => [$invalid, null];
        }
    }

    #[DataProvider('origins')]
    public function test_only_a_plain_public_https_origin_is_trusted(mixed $configured, ?string $origin): void
    {
        $this->configure('production', true, $configured);

        $response = $this->get('/sluzby')->assertOk();
        if ($origin === null) {
            // Nothing absolute is guessed from the request.
            $response->assertDontSee('rel="canonical"', false)->assertDontSee('og:url', false)->assertDontSee('og:image', false)
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        } else {
            $response->assertSee('<link rel="canonical" href="'.$origin.'/sluzby">', false)->assertHeaderMissing('X-Robots-Tag');
        }
    }

    private function openToSearchEngines(): void
    {
        $this->configure('production', true, self::ORIGIN);
    }

    private function configure(string $environment, mixed $enabled, mixed $origin): void
    {
        $this->app['env'] = $environment;
        config(['seo.explicit_production' => $environment === 'production', 'seo.indexing_enabled' => $enabled, 'seo.canonical_origin' => $origin]);
    }

    /**
     * @return list<string>
     */
    private function publicPaths(): array
    {
        return [...self::STATIC_PAGES, ...array_map(static fn (array $service): string => '/sluzby/'.$service['slug'], config('site_catalog.services'))];
    }

    /**
     * @return list<string>
     */
    private function sitemap(): array
    {
        $response = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml);
        $this->assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $xml->getNamespaces()['']);

        $urls = [];
        foreach ($xml->url as $url) {
            $this->assertCount(1, $url->children());
            $urls[] = (string) $url->loc;
        }

        return $urls;
    }

    private function headOf(string $path): DOMXPath
    {
        return $this->xpath($this->get($path)->assertOk()->getContent());
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function content(DOMXPath $head, string $query): string
    {
        return $head->query($query)->item(0)->textContent;
    }

    /**
     * @return array<string, mixed>
     */
    private function structuredData(DOMXPath $head): array
    {
        return json_decode($this->content($head, '//script[@type="application/ld+json"]'), true, flags: JSON_THROW_ON_ERROR);
    }
}
