<?php

namespace Tests\Unit;

use App\Services\Site\ServiceCatalog;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ServiceCatalogTest extends TestCase
{
    public function test_it_formats_euro_cents_in_slovak_format(): void
    {
        $nbsp = "\u{00A0}";

        $this->assertSame("45{$nbsp}€", ServiceCatalog::formatEuroCents(4500));
        $this->assertSame("45,50{$nbsp}€", ServiceCatalog::formatEuroCents(4550));
        $this->assertSame("0,05{$nbsp}€", ServiceCatalog::formatEuroCents(5));
        $this->assertSame("1{$nbsp}234,50{$nbsp}€", ServiceCatalog::formatEuroCents(123450));
        $this->assertSame("0{$nbsp}€", ServiceCatalog::formatEuroCents(0));
    }

    public function test_it_groups_prices_by_service_in_catalog_order(): void
    {
        $config = $this->validConfig();
        $config['prices'] = [
            ['id' => 'b-1', 'service_id' => 'b', 'label' => 'Druhá', 'price_cents' => 2000],
            ['id' => 'a-1', 'service_id' => 'a', 'label' => 'Prvá', 'price_cents' => 1550],
        ];

        $list = $this->catalog($config)->priceList();

        $this->assertSame(['a', 'b'], array_column($list, 'serviceId'));
        $this->assertSame([
            ['id' => 'a-1', 'label' => 'Prvá', 'priceCents' => 1550, 'priceFormatted' => "15,50\u{00A0}€"],
        ], $list[0]['items']);
    }

    public function test_it_returns_empty_items_without_confirmed_prices(): void
    {
        $list = $this->catalog($this->validConfig())->priceList();

        $this->assertSame([[], []], array_column($list, 'items'));
    }

    public function test_hidden_price_items_are_left_out_of_the_public_price_list(): void
    {
        $config = $this->validConfig();
        $config['prices'] = [
            ['id' => 'a-1', 'service_id' => 'a', 'label' => 'Viditeľná', 'price_cents' => 1000],
            ['id' => 'a-2', 'service_id' => 'a', 'label' => 'Skrytá', 'price_cents' => 2000, 'hidden' => true],
            ['id' => 'b-1', 'service_id' => 'b', 'label' => 'Len skrytá', 'price_cents' => 3000, 'hidden' => true],
        ];
        $catalog = $this->catalog($config);

        $this->assertSame([['a-1'], []], array_map(fn (array $entry): array => array_column($entry['items'], 'id'), $catalog->priceList()));
        $this->assertSame('a-1', $catalog->findVisiblePrice('a', 'a-1')['id']);
        $this->assertNull($catalog->findVisiblePrice('a', 'a-2'));
        $this->assertNull($catalog->findVisiblePrice('b', 'a-1'));
        $this->assertNull($catalog->findVisiblePrice('b', 'b-1'));
    }

    public function test_a_promoted_item_costs_the_promotion_price_everywhere(): void
    {
        $catalog = $this->catalog($this->validConfig())->withPrices([
            ['id' => 'a-1', 'service_id' => 'a', 'label' => 'Prvá', 'price_cents' => 1550, 'promotion' => ['price_cents' => 1240, 'ends_on' => '2027-03-28']],
            ['id' => 'a-2', 'service_id' => 'a', 'label' => 'Druhá', 'price_cents' => 2000],
        ]);

        $promoted = ['id' => 'a-1', 'label' => 'Prvá', 'priceCents' => 1240, 'priceFormatted' => "12,40\u{00A0}€",
            'promotion' => ['regularPriceFormatted' => "15,50\u{00A0}€", 'endsOn' => '2027-03-28']];
        $this->assertSame($promoted, $catalog->priceList()[0]['items'][0]);
        $this->assertSame([$promoted], $catalog->promotedPrices('a'));
        $this->assertSame([], $catalog->promotedPrices('b'));
        $this->assertSame([1240, 1550], [$catalog->findVisiblePrice('a', 'a-1')['price_cents'], $catalog->findVisiblePrice('a', 'a-1')['regular_price_cents']]);
    }

    public function test_it_finds_a_service_by_slug(): void
    {
        $catalog = $this->catalog($this->validConfig());

        $this->assertSame('b', $catalog->findServiceBySlug('sluzba-b')['id']);
        $this->assertNull($catalog->findServiceBySlug('neexistuje'));
    }

    /**
     * @return iterable<string, array{0: callable(array): array}>
     */
    public static function invalidConfigs(): iterable
    {
        yield 'no services' => [fn (array $c): array => [...$c, 'services' => []]];
        yield 'duplicate service id' => [function (array $c): array {
            $c['services'][1]['id'] = 'a';

            return $c;
        }];
        yield 'duplicate slug' => [function (array $c): array {
            $c['services'][1]['slug'] = 'sluzba-a';

            return $c;
        }];
        yield 'numeric service id' => [function (array $c): array {
            $c['services'][0]['id'] = '123';
            $c['categories'][0]['services'] = ['123', 'b'];

            return $c;
        }];
        yield 'numeric category id' => [function (array $c): array {
            $c['categories'][0]['id'] = '7';

            return $c;
        }];
        yield 'invalid slug' => [function (array $c): array {
            $c['services'][0]['slug'] = 'Služba A';

            return $c;
        }];
        yield 'missing name' => [function (array $c): array {
            unset($c['services'][0]['name']);

            return $c;
        }];
        yield 'unknown service in category' => [function (array $c): array {
            $c['categories'][0]['services'][] = 'missing';

            return $c;
        }];
        yield 'service listed twice in a category' => [function (array $c): array {
            $c['categories'][0]['services'] = ['a', 'a', 'b'];

            return $c;
        }];
        yield 'service without category' => [function (array $c): array {
            $c['categories'][0]['services'] = ['a'];
            $c['categories'][1]['services'] = ['a'];

            return $c;
        }];
        yield 'price for unknown service' => [fn (array $c): array => [...$c, 'prices' => [
            ['id' => 'x', 'service_id' => 'missing', 'label' => 'X', 'price_cents' => 100],
        ]]];
        yield 'price as float' => [fn (array $c): array => [...$c, 'prices' => [
            ['id' => 'x', 'service_id' => 'a', 'label' => 'X', 'price_cents' => 10.5],
        ]]];
        yield 'price as string' => [fn (array $c): array => [...$c, 'prices' => [
            ['id' => 'x', 'service_id' => 'a', 'label' => 'X', 'price_cents' => '1000'],
        ]]];
        yield 'negative price' => [fn (array $c): array => [...$c, 'prices' => [
            ['id' => 'x', 'service_id' => 'a', 'label' => 'X', 'price_cents' => -1],
        ]]];
        yield 'duplicate price id' => [fn (array $c): array => [...$c, 'prices' => [
            ['id' => 'x', 'service_id' => 'a', 'label' => 'X', 'price_cents' => 100],
            ['id' => 'x', 'service_id' => 'b', 'label' => 'Y', 'price_cents' => 200],
        ]]];
        yield 'hidden explicitly null' => [fn (array $c): array => [...$c, 'prices' => [
            ['id' => 'x', 'service_id' => 'a', 'label' => 'X', 'price_cents' => 100, 'hidden' => null],
        ]]];
        yield 'price id longer than the order form accepts' => [fn (array $c): array => [...$c, 'prices' => [
            ['id' => str_repeat('x', 65), 'service_id' => 'a', 'label' => 'X', 'price_cents' => 100],
        ]]];
        yield 'label too long to store' => [fn (array $c): array => [...$c, 'prices' => [
            ['id' => 'x', 'service_id' => 'a', 'label' => str_repeat('X', 256), 'price_cents' => 100],
        ]]];
        yield 'price above the limit' => [fn (array $c): array => [...$c, 'prices' => [
            ['id' => 'x', 'service_id' => 'a', 'label' => 'X', 'price_cents' => 100_000_000],
        ]]];
        foreach (['zero' => 0, 'negative' => -1, 'equal' => 100, 'higher' => 101] as $name => $cents) {
            yield "promotion price {$name}" => [fn (array $c): array => [...$c, 'prices' => [
                ['id' => 'x', 'service_id' => 'a', 'label' => 'X', 'price_cents' => 100, 'promotion' => ['price_cents' => $cents, 'ends_on' => '2027-03-28']],
            ]]];
        }
        yield 'hidden not a boolean' => [fn (array $c): array => [...$c, 'prices' => [
            ['id' => 'x', 'service_id' => 'a', 'label' => 'X', 'price_cents' => 100, 'hidden' => 'yes'],
        ]]];
    }

    /**
     * @param  callable(array): array  $mutate
     */
    #[DataProvider('invalidConfigs')]
    public function test_it_rejects_an_invalid_config(callable $mutate): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->catalog($mutate($this->validConfig()));
    }

    /**
     * Price items are passed apart from the config (they come from site_prices); tests keep them under 'prices'.
     *
     * @param  array<string, mixed>  $config
     */
    private function catalog(array $config): ServiceCatalog
    {
        return new ServiceCatalog($config, $config['prices'] ?? []);
    }

    /**
     * @return array<string, mixed>
     */
    private function validConfig(): array
    {
        return [
            'categories' => [
                ['id' => 'prva', 'name' => 'Prvá', 'image' => '/a.webp', 'services' => ['a', 'b']],
                ['id' => 'druha', 'name' => 'Druhá', 'image' => '/b.webp', 'services' => ['b']],
            ],
            'services' => [
                ['id' => 'a', 'slug' => 'sluzba-a', 'name' => 'Služba A', 'summary' => 'Popis A.'],
                ['id' => 'b', 'slug' => 'sluzba-b', 'name' => 'Služba B', 'summary' => 'Popis B.'],
            ],
            'prices' => [],
        ];
    }
}
