<?php

namespace App\Services\Site;

use App\Models\SitePromotion;
use Carbon\CarbonInterface;

/**
 * Server-side price of existing public price items with their promotions: the single place that decides
 * whether a promotion applies at a given moment. ServiceCatalog gets its items from here, so the Cenník,
 * the service page, the order form and the inquiry check (SiteInquiryService) always use the same price.
 *
 * A promotion applies when it is enabled, the moment lies within its period (PromotionPeriod) and its
 * price is above zero and below the item's current regular price. A regular price lowered to the
 * promotion price or below makes the promotion inapplicable; the regular price is then charged.
 * Hidden items never get a promotion price. Nothing is cached here: every call reads the current
 * promotions, and a computed price is valid until PromotionPeriod::nextBoundaryAfter() at most.
 */
final class PromotionPricing
{
    /**
     * The same items for ServiceCatalog: an item with a promotion that applies at the given moment gets it
     * as "promotion", its price_cents stays the regular price.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function withPromotions(array $items, CarbonInterface $at, bool $lock = false): array
    {
        $prices = $this->forItems($items, $at, $lock);

        return array_map(static function (array $item) use ($prices): array {
            $promotion = $prices[$item['id']]['promotion'];

            return $promotion === null ? $item : [
                ...$item,
                'promotion' => ['price_cents' => $promotion['priceCents'], 'ends_on' => $promotion['endsOn']],
            ];
        }, $items);
    }

    public static function isApplicable(int $regularCents, int $promoCents): bool
    {
        return $promoCents > 0 && $promoCents < $regularCents;
    }

    /**
     * Price of each given item at the given moment, by item id.
     *
     * @param  list<array{id: string, price_cents: int, hidden?: bool}>  $items  items with their regular price
     * @param  bool  $lock  read the promotions as they are now, not as an open transaction's snapshot shows them
     * @return array<string, array{regularCents: int, priceCents: int, promotion: ?array{id: int, priceCents: int, startsOn: string, endsOn: string, endsBefore: string}}>
     */
    public function forItems(array $items, CarbonInterface $at, bool $lock = false): array
    {
        $result = [];
        foreach ($items as $item) {
            $result[$item['id']] = [
                'regularCents' => $item['price_cents'],
                'priceCents' => $item['price_cents'],
                'promotion' => null,
            ];
        }

        $visible = array_values(array_filter($items, static fn (array $item): bool => ! ($item['hidden'] ?? false)));
        if ($visible === [] || ! SitePromotion::tableExists()) {
            return $result;
        }

        $byId = array_column($visible, 'price_cents', 'id');
        $today = PromotionPeriod::localDate($at);

        // Periods are whole local days, so the date filter is exact; the moment is checked once more below.
        $promotions = SitePromotion::query()
            ->whereIn('price_id', array_keys($byId))
            ->where('is_enabled', true)
            ->where('starts_on', '<=', $today)
            ->where('ends_on', '>=', $today)
            ->orderBy('id')
            ->when($lock, static fn ($query) => $query->sharedLock())
            ->get();

        foreach ($promotions as $promotion) {
            $id = $promotion->price_id;
            // At most one enabled promotion per item is open (site_promotions.open_slot); the first one wins otherwise.
            if ($result[$id]['promotion'] !== null) {
                continue;
            }

            $period = $promotion->period();
            if (! $period->contains($at) || ! self::isApplicable($byId[$id], $promotion->promo_price_cents)) {
                continue;
            }

            $result[$id]['priceCents'] = $promotion->promo_price_cents;
            $result[$id]['promotion'] = [
                'id' => $promotion->id,
                'priceCents' => $promotion->promo_price_cents,
                'startsOn' => $period->startsOn,
                'endsOn' => $period->endsOn,
                'endsBefore' => $period->endsBefore->toIso8601String(),
            ];
        }

        return $result;
    }
}
