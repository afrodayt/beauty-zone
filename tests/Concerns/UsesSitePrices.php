<?php

namespace Tests\Concerns;

use App\Models\SitePrice;

/**
 * Replaces the public price list (site_prices) with synthetic items. Needs RefreshDatabase.
 */
trait UsesSitePrices
{
    /**
     * @param  list<array{id: string, service_id: string, label: string, price_cents: int, hidden?: bool}>  $prices
     */
    protected function usePrices(array $prices): void
    {
        SitePrice::query()->delete();

        foreach ($prices as $index => $price) {
            SitePrice::query()->create([
                'id' => $price['id'],
                'service_id' => $price['service_id'],
                'label' => $price['label'],
                'price_cents' => $price['price_cents'],
                'is_hidden' => $price['hidden'] ?? false,
                'sort_order' => ($index + 1) * 10,
            ]);
        }
    }
}
