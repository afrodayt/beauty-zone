<?php

namespace App\Services\Site;

use InvalidArgumentException;

/**
 * Read-only access to the public service catalog and price list: the single source for
 * every public page and the order form.
 *
 * Services and categories come from config/site_catalog.php; price items come from the
 * site_prices table with the promotions that apply now, both edited in the admin (see AppServiceProvider).
 * Everything is validated on construction. A price item's price_cents is what the visitor is offered now:
 * the promotion price while a promotion applies, otherwise the regular price.
 */
final class ServiceCatalog
{
    private const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    // Service and category ids start with a letter: PHP turns numeric-string array keys into ints.
    private const ID_PATTERN = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/';

    // Limits shared with the order form and the site_inquiries table, which stores ids and snapshots.
    public const ID_MAX = 64;

    public const TEXT_MAX = 255;

    public const PRICE_CENTS_MAX = 99_999_999;

    /** @var array<string, array{id: string, name: string, image: string, services: list<string>}> */
    private array $categories = [];

    /** @var array<string, array{id: string, slug: string, name: string, summary: string}> */
    private array $services = [];

    /** @var array<string, list<array{id: string, service_id: string, label: string, price_cents: int, regular_price_cents: int, promotion_ends_on: ?string, hidden: bool}>> */
    private array $pricesByService = [];

    /**
     * @param  array<string, mixed>  $config  services and categories (config/site_catalog.php)
     * @param  list<array<string, mixed>>  $prices  price items in display order:
     *                                              id, service_id, label, price_cents (regular), optional hidden
     *                                              and promotion (price_cents, ends_on) when one applies now
     */
    public function __construct(array $config, array $prices = [])
    {
        $this->loadServices($config['services'] ?? null);
        $this->loadCategories($config['categories'] ?? null);
        $this->loadPrices($prices);
    }

    /**
     * The same services with other price items (same shape as in the constructor).
     *
     * @param  list<array<string, mixed>>  $prices
     */
    public function withPrices(array $prices): self
    {
        $catalog = clone $this;
        $catalog->pricesByService = [];
        $catalog->loadPrices($prices);

        return $catalog;
    }

    /**
     * Catalog for every public page: categories and services, no prices.
     *
     * @return array{categories: list<array<string, mixed>>, services: list<array<string, mixed>>}
     */
    public function publicCatalog(): array
    {
        $categories = [];
        foreach ($this->categories as $category) {
            $categories[] = [
                'id' => $category['id'],
                'name' => $category['name'],
                'image' => $category['image'],
                'url' => route('site.services', absolute: false).'#'.$category['id'],
                'serviceIds' => $category['services'],
            ];
        }

        $services = [];
        foreach ($this->services as $service) {
            $categoryIds = $this->categoryIdsFor($service['id']);
            $services[] = [
                'id' => $service['id'],
                'slug' => $service['slug'],
                'name' => $service['name'],
                'summary' => $service['summary'],
                'url' => route('site.service', ['slug' => $service['slug']], absolute: false),
                'pricingUrl' => route('site.pricing', absolute: false).'#'.$service['slug'],
                'categoryIds' => $categoryIds,
                'image' => $this->categories[$categoryIds[0]]['image'],
                // Only whether the Cenník has amounts for it; the amounts go only to /cennik and the order form.
                'hasPrices' => $this->visiblePrices($service['id']) !== [],
            ];
        }

        return ['categories' => $categories, 'services' => $services];
    }

    /**
     * Public price list (Cenník and the order form), grouped by service in catalog order.
     * Hidden items are left out.
     *
     * @return list<array{serviceId: string, items: list<array<string, mixed>>}>
     */
    public function priceList(): array
    {
        $list = [];
        foreach ($this->services as $serviceId => $service) {
            $list[] = ['serviceId' => $serviceId, 'items' => array_map(self::publicPrice(...), $this->visiblePrices($serviceId))];
        }

        return $list;
    }

    /**
     * Visible items of one service with a promotion that applies now (the service page).
     *
     * @return list<array<string, mixed>>
     */
    public function promotedPrices(string $serviceId): array
    {
        return array_values(array_filter(
            array_map(self::publicPrice(...), $this->visiblePrices($serviceId)),
            static fn (array $price): bool => isset($price['promotion']),
        ));
    }

    /**
     * A price item as the site gets it. priceCents is the price to show and to confirm; "promotion" (the regular
     * price and the last day) is present only while a promotion applies.
     *
     * @param  array{id: string, service_id: string, label: string, price_cents: int, regular_price_cents: int, promotion_ends_on: ?string, hidden: bool}  $price
     * @return array{id: string, label: string, priceCents: int, priceFormatted: string, promotion?: array{regularPriceFormatted: string, endsOn: string}}
     */
    public static function publicPrice(array $price): array
    {
        $public = [
            'id' => $price['id'],
            'label' => $price['label'],
            'priceCents' => $price['price_cents'],
            'priceFormatted' => self::formatEuroCents($price['price_cents']),
        ];
        if ($price['promotion_ends_on'] !== null) {
            $public['promotion'] = [
                'regularPriceFormatted' => self::formatEuroCents($price['regular_price_cents']),
                'endsOn' => $price['promotion_ends_on'],
            ];
        }

        return $public;
    }

    /**
     * @return array{id: string, slug: string, name: string, summary: string}|null
     */
    public function findServiceBySlug(string $slug): ?array
    {
        foreach ($this->services as $service) {
            if ($service['slug'] === $slug) {
                return $service;
            }
        }

        return null;
    }

    /**
     * @return array{id: string, slug: string, name: string, summary: string}|null
     */
    public function findService(string $id): ?array
    {
        return $this->services[$id] ?? null;
    }

    /**
     * A price item that is shown in the Cenník and belongs to the given service.
     *
     * @return array{id: string, service_id: string, label: string, price_cents: int, regular_price_cents: int, promotion_ends_on: ?string, hidden: bool}|null
     */
    public function findVisiblePrice(string $serviceId, string $priceId): ?array
    {
        foreach ($this->visiblePrices($serviceId) as $price) {
            if ($price['id'] === $priceId) {
                return $price;
            }
        }

        return null;
    }

    /**
     * Slovak EUR format: "45 €", "45,50 €", "1 234,50 €" (non-breaking spaces).
     */
    public static function formatEuroCents(int $cents): string
    {
        $decimals = $cents % 100 === 0 ? 0 : 2;

        return number_format($cents / 100, $decimals, ',', "\u{00A0}")."\u{00A0}€";
    }

    /**
     * @return list<array{id: string, service_id: string, label: string, price_cents: int, regular_price_cents: int, promotion_ends_on: ?string, hidden: bool}>
     */
    private function visiblePrices(string $serviceId): array
    {
        return array_values(array_filter(
            $this->pricesByService[$serviceId] ?? [],
            static fn (array $price): bool => ! $price['hidden'],
        ));
    }

    /**
     * @return list<string>
     */
    private function categoryIdsFor(string $serviceId): array
    {
        $ids = [];
        foreach ($this->categories as $category) {
            if (in_array($serviceId, $category['services'], true)) {
                $ids[] = $category['id'];
            }
        }

        return $ids;
    }

    private function loadServices(mixed $services): void
    {
        if (! is_array($services) || ! array_is_list($services) || $services === []) {
            throw new InvalidArgumentException('Site catalog: "services" must be a non-empty list.');
        }

        $slugs = [];
        foreach ($services as $index => $service) {
            $where = "services[{$index}]";
            $id = $this->requireString($service, 'id', $where, self::ID_MAX);
            $slug = $this->requireString($service, 'slug', $where);

            if (! preg_match(self::ID_PATTERN, $id)) {
                throw new InvalidArgumentException("Site catalog: invalid service id \"{$id}\" in {$where}.");
            }
            if (isset($this->services[$id])) {
                throw new InvalidArgumentException("Site catalog: duplicate service id \"{$id}\".");
            }
            if (! preg_match(self::SLUG_PATTERN, $slug)) {
                throw new InvalidArgumentException("Site catalog: invalid slug \"{$slug}\" in {$where}.");
            }
            if (isset($slugs[$slug])) {
                throw new InvalidArgumentException("Site catalog: duplicate service slug \"{$slug}\".");
            }
            $slugs[$slug] = true;

            $this->services[$id] = [
                'id' => $id,
                'slug' => $slug,
                'name' => $this->requireString($service, 'name', $where),
                'summary' => $this->requireString($service, 'summary', $where),
            ];
        }
    }

    private function loadCategories(mixed $categories): void
    {
        if (! is_array($categories) || ! array_is_list($categories) || $categories === []) {
            throw new InvalidArgumentException('Site catalog: "categories" must be a non-empty list.');
        }

        foreach ($categories as $index => $category) {
            $where = "categories[{$index}]";
            $id = $this->requireString($category, 'id', $where, self::ID_MAX);

            if (isset($this->categories[$id])) {
                throw new InvalidArgumentException("Site catalog: duplicate category id \"{$id}\".");
            }
            if (! preg_match(self::ID_PATTERN, $id)) {
                throw new InvalidArgumentException("Site catalog: invalid category id \"{$id}\".");
            }

            $serviceIds = $category['services'] ?? null;
            if (! is_array($serviceIds) || ! array_is_list($serviceIds) || $serviceIds === []) {
                throw new InvalidArgumentException("Site catalog: {$where}.services must be a non-empty list.");
            }
            foreach ($serviceIds as $serviceId) {
                if (! is_string($serviceId) || ! isset($this->services[$serviceId])) {
                    throw new InvalidArgumentException("Site catalog: {$where} refers to an unknown service.");
                }
            }
            if (count(array_unique($serviceIds)) !== count($serviceIds)) {
                throw new InvalidArgumentException("Site catalog: {$where} lists a service twice.");
            }

            $this->categories[$id] = [
                'id' => $id,
                'name' => $this->requireString($category, 'name', $where),
                'image' => $this->requireString($category, 'image', $where),
                'services' => $serviceIds,
            ];
        }

        foreach ($this->services as $serviceId => $service) {
            if ($this->categoryIdsFor($serviceId) === []) {
                throw new InvalidArgumentException("Site catalog: service \"{$serviceId}\" has no category.");
            }
        }
    }

    private function loadPrices(mixed $prices): void
    {
        if (! is_array($prices) || ! array_is_list($prices)) {
            throw new InvalidArgumentException('Site catalog: "prices" must be a list.');
        }

        $ids = [];
        foreach ($prices as $index => $price) {
            $where = "prices[{$index}]";
            $id = $this->requireString($price, 'id', $where, self::ID_MAX);
            $serviceId = $this->requireString($price, 'service_id', $where);
            $cents = is_array($price) ? ($price['price_cents'] ?? null) : null;
            // A present key must hold a boolean: an explicit null does not make the item public.
            $hidden = is_array($price) && array_key_exists('hidden', $price) ? $price['hidden'] : false;

            if (isset($ids[$id])) {
                throw new InvalidArgumentException("Site catalog: duplicate price id \"{$id}\".");
            }
            $ids[$id] = true;

            if (! isset($this->services[$serviceId])) {
                throw new InvalidArgumentException("Site catalog: {$where} refers to an unknown service.");
            }
            if (! is_int($cents) || $cents < 0 || $cents > self::PRICE_CENTS_MAX) {
                throw new InvalidArgumentException("Site catalog: {$where}.price_cents must be an integer from 0 to ".self::PRICE_CENTS_MAX.'.');
            }
            if (! is_bool($hidden)) {
                throw new InvalidArgumentException("Site catalog: {$where}.hidden must be a boolean.");
            }

            $promotion = $price['promotion'] ?? null;
            if ($promotion !== null && ! PromotionPricing::isApplicable($cents, $promotion['price_cents'])) {
                throw new InvalidArgumentException("Site catalog: {$where}.promotion must cost more than zero and less than the item.");
            }

            $this->pricesByService[$serviceId][] = [
                'id' => $id,
                'service_id' => $serviceId,
                'label' => $this->requireString($price, 'label', $where),
                'price_cents' => $promotion['price_cents'] ?? $cents,
                'regular_price_cents' => $cents,
                'promotion_ends_on' => $promotion['ends_on'] ?? null,
                'hidden' => $hidden,
            ];
        }
    }

    private function requireString(mixed $row, string $key, string $where, int $max = self::TEXT_MAX): string
    {
        $value = is_array($row) ? ($row[$key] ?? null) : null;
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $max) {
            throw new InvalidArgumentException("Site catalog: {$where}.{$key} must be a non-empty string of at most {$max} characters.");
        }

        return $value;
    }
}
