<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\UsesSitePrices;
use Tests\TestCase;

class SitePagesTest extends TestCase
{
    use RefreshDatabase;
    use UsesSitePrices;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_the_catalog_has_nine_services_in_four_categories(): void
    {
        $catalog = $this->pageData($this->get('/sluzby'))['catalog'];

        $this->assertCount(9, $catalog['services']);
        $this->assertSame(['epilacia', 'tvar', 'telo', 'obocie-pmu'], array_column($catalog['categories'], 'id'));
        $this->assertCount(9, array_unique(array_column($catalog['services'], 'url')));
    }

    public function test_hifu_and_vascular_removal_are_one_record_in_two_categories(): void
    {
        $catalog = $this->pageData($this->get('/sluzby'))['catalog'];
        $categories = array_column($catalog['categories'], 'serviceIds', 'id');
        $services = array_column($catalog['services'], null, 'id');

        foreach (['hifu' => '/sluzby/hifu-lifting', 'vascular-removal' => '/sluzby/odstranenie-cievok'] as $id => $url) {
            $this->assertContains($id, $categories['tvar']);
            $this->assertContains($id, $categories['telo']);
            $this->assertSame(['tvar', 'telo'], $services[$id]['categoryIds']);
            $this->assertSame($url, $services[$id]['url']);
        }
    }

    public function test_every_service_page_is_available(): void
    {
        $catalog = $this->pageData($this->get('/sluzby'))['catalog'];

        foreach ($catalog['services'] as $service) {
            $response = $this->get($service['url']);

            $response->assertOk();
            $response->assertSee('<title>'.e($service['name']).' | Beauty Zone Poprad</title>', false);
            $this->assertSame($service['id'], $this->pageData($response)['serviceId']);
            $this->assertSame('/cennik#'.$service['slug'], $service['pricingUrl']);
        }
    }

    public function test_an_unknown_service_returns_404(): void
    {
        $this->get('/sluzby/neexistuje')->assertNotFound();
        $this->get('/sluzby/HIFU-lifting')->assertNotFound();
    }

    public function test_prices_are_sent_only_to_price_list_and_shared_order_form_pages(): void
    {
        foreach (['/sluzby', '/sluzby/hifu-lifting'] as $url) {
            $this->assertArrayNotHasKey('prices', $this->pageData($this->get($url)), $url);
        }

        $prices = $this->pageData($this->get('/cennik'))['prices'];
        $this->assertCount(9, $prices);

        // Stage 3: the order form shows the amount of the chosen item, so it gets the same public list.
        $this->assertSame($prices, $this->pageData($this->get('/objednavka'))['prices']);
        $this->assertSame($prices, $this->pageData($this->get('/'))['prices']);
    }

    public function test_the_price_list_shows_no_amounts_without_a_confirmed_price_list(): void
    {
        $prices = $this->pageData($this->get('/cennik'))['prices'];

        $this->assertSame([], array_merge(...array_column($prices, 'items')));
    }

    public function test_the_price_list_uses_amounts_from_the_server_price_table(): void
    {
        $this->usePrices([
            ['id' => 'hifu-face', 'service_id' => 'hifu', 'label' => 'Tvár', 'price_cents' => 12050],
        ]);

        $prices = array_column($this->pageData($this->get('/cennik'))['prices'], 'items', 'serviceId');

        $this->assertSame([
            ['id' => 'hifu-face', 'label' => 'Tvár', 'priceCents' => 12050, 'priceFormatted' => "120,50\u{00A0}€"],
        ], $prices['hifu']);
    }

    public function test_amounts_do_not_leak_outside_public_price_list_and_order_form_pages(): void
    {
        $this->usePrices([
            ['id' => 'leak-check-item', 'service_id' => 'hifu', 'label' => 'Kontrolná položka', 'price_cents' => 98765],
        ]);

        foreach (['/sluzby', '/sluzby/hifu-lifting', '/sluzby/peelingy'] as $url) {
            $response = $this->get($url);
            $data = $this->pageData($response);

            $this->assertArrayNotHasKey('prices', $data, $url);
            // @json escapes non-ASCII, so search the decoded page data as well as the raw HTML.
            $decoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            foreach (['leak-check-item', 'Kontrolná položka', '98765', '987,65'] as $needle) {
                $this->assertStringNotContainsString($needle, $response->getContent(), "{$url}: {$needle}");
                $this->assertStringNotContainsString($needle, $decoded, "{$url} (page data): {$needle}");
            }
        }

        $services = array_column($this->pageData($this->get('/sluzby'))['catalog']['services'], 'hasPrices', 'id');
        $this->assertTrue($services['hifu']);
        $this->assertFalse($services['peeling']);

        foreach (['/cennik', '/objednavka', '/'] as $url) {
            $this->assertStringContainsString('leak-check-item', $this->get($url)->getContent(), $url);
        }
    }

    public function test_the_homepage_gets_the_catalog_menu(): void
    {
        $data = $this->pageData($this->get('/'));

        $this->assertSame('home', $data['page']);
        $this->assertCount(9, $data['catalog']['services']);
    }

    /**
     * @return array<string, mixed>
     */
    private function pageData(TestResponse $response): array
    {
        $response->assertOk();
        $matched = preg_match(
            '#<script type="application/json" id="bz-page-data">(.*?)</script>#s',
            $response->getContent(),
            $match
        );
        $this->assertSame(1, $matched, 'Page data script is missing.');

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }
}
