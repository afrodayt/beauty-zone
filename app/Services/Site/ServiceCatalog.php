<?php

namespace App\Services\Site;

use InvalidArgumentException;

/**
 * Read-only access to the public service catalog and price list
 * (config/site_catalog.php). Validates the config once, on construction.
 */
final class ServiceCatalog
{
    private const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    // Service and category ids start with a letter: PHP turns numeric-string array keys into ints.
    private const ID_PATTERN = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/';

    /** @var array<string, array{id: string, name: string, image: string, services: list<string>}> */
    private array $categories = [];

    /** @var array<string, array{id: string, slug: string, name: string, summary: string}> */
    private array $services = [];

    /** @var array<string, list<array{id: string, service_id: string, label: string, price_cents: int}>> */
    private array $pricesByService = [];

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config)
    {
        $this->loadServices($config['services'] ?? null);
        $this->loadCategories($config['categories'] ?? null);
        $this->loadPrices($config['prices'] ?? null);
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
                // Only whether the Cenník has amounts for it; the amounts themselves stay on /cennik.
                'hasPrices' => isset($this->pricesByService[$service['id']]),
            ];
        }

        return ['categories' => $categories, 'services' => $services];
    }

    /**
     * Price list for the Cenník page only, grouped by service in catalog order.
     *
     * @return list<array{serviceId: string, items: list<array{id: string, label: string, priceCents: int, priceFormatted: string}>}>
     */
    public function priceList(): array
    {
        $list = [];
        foreach ($this->services as $serviceId => $service) {
            $items = array_map(static fn (array $price): array => [
                'id' => $price['id'],
                'label' => $price['label'],
                'priceCents' => $price['price_cents'],
                'priceFormatted' => self::formatEuroCents($price['price_cents']),
            ], $this->pricesByService[$serviceId] ?? []);

            $list[] = ['serviceId' => $serviceId, 'items' => $items];
        }

        return $list;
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
     * Slovak EUR format: "45 €", "45,50 €", "1 234,50 €" (non-breaking spaces).
     */
    public static function formatEuroCents(int $cents): string
    {
        $decimals = $cents % 100 === 0 ? 0 : 2;

        return number_format($cents / 100, $decimals, ',', "\u{00A0}")."\u{00A0}€";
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
            $id = $this->requireString($service, 'id', $where);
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
            $id = $this->requireString($category, 'id', $where);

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
            $id = $this->requireString($price, 'id', $where);
            $serviceId = $this->requireString($price, 'service_id', $where);
            $cents = is_array($price) ? ($price['price_cents'] ?? null) : null;

            if (isset($ids[$id])) {
                throw new InvalidArgumentException("Site catalog: duplicate price id \"{$id}\".");
            }
            $ids[$id] = true;

            if (! isset($this->services[$serviceId])) {
                throw new InvalidArgumentException("Site catalog: {$where} refers to an unknown service.");
            }
            if (! is_int($cents) || $cents < 0) {
                throw new InvalidArgumentException("Site catalog: {$where}.price_cents must be a non-negative integer.");
            }

            $this->pricesByService[$serviceId][] = [
                'id' => $id,
                'service_id' => $serviceId,
                'label' => $this->requireString($price, 'label', $where),
                'price_cents' => $cents,
            ];
        }
    }

    private function requireString(mixed $row, string $key, string $where): string
    {
        $value = is_array($row) ? ($row[$key] ?? null) : null;
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("Site catalog: {$where}.{$key} must be a non-empty string.");
        }

        return $value;
    }
}
