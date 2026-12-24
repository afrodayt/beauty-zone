<?php

namespace App\Http\Resources\Admin;

use App\Models\SitePromotion;
use App\Services\Site\PromotionPeriod;
use App\Services\Site\PromotionPricing;
use App\Services\Site\ServiceCatalog;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A promotion for the admin list, with its item's current regular price and its state at $now.
 *
 * @mixin SitePromotion
 */
class SitePromotionResource extends JsonResource
{
    /**
     * @param  array<string, string>  $serviceNames  catalog service names by id
     */
    public function __construct(SitePromotion $promotion, private readonly CarbonInterface $now, private readonly array $serviceNames)
    {
        parent::__construct($promotion);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var SitePromotion $promotion */
        $promotion = $this->resource;
        $price = $promotion->price;
        $period = $promotion->period();
        $regular = $price->price_cents;
        $promo = $promotion->promo_price_cents;
        $applicable = PromotionPricing::isApplicable($regular, $promo);
        $serviceName = $this->serviceNames[$price->service_id] ?? null;
        $state = $promotion->stateAt($this->now);

        $warnings = [];
        if (! $applicable) {
            $warnings[] = 'Обычная цена (od '.ServiceCatalog::formatEuroCents($regular).') не выше акционной — акция не применяется. '
                .'Измените акционную цену или обычную цену в «Услуги и цены».';
        }
        if ($price->is_hidden) {
            $warnings[] = 'Позиция скрыта на сайте — акцию по ней не увидят, пока её не покажут.';
        }
        if ($serviceName === null) {
            $warnings[] = 'Услуги этой позиции больше нет в каталоге сайта.';
        }

        return [
            'id' => $promotion->id,
            'price_id' => $price->id,
            'service_id' => $price->service_id,
            'service_name' => $serviceName,
            'label' => $price->label,
            'item_hidden' => $price->is_hidden,
            'regular_price_cents' => $regular,
            'regular_price_formatted' => ServiceCatalog::formatEuroCents($regular),
            'promo_price_cents' => $promo,
            // For the edit field: "45.50", no floating point.
            'promo_price' => sprintf('%d.%02d', intdiv($promo, 100), $promo % 100),
            'promo_price_formatted' => ServiceCatalog::formatEuroCents($promo),
            'discount_percent' => $applicable ? (int) floor(($regular - $promo) * 100 / $regular) : null,
            'starts_on' => $period->startsOn,
            'ends_on' => $period->endsOn,
            // Exact moments in the salon's time zone; ends_before is exclusive (the midnight after the last day).
            'starts_at' => $period->startsAt->toIso8601String(),
            'ends_before' => $period->endsBefore->toIso8601String(),
            'is_enabled' => $promotion->is_enabled,
            'state' => $state,
            // Whether the server price (PromotionPricing) would use this promotion right now: on, within its period,
            // below the current regular price and on a visible item. "active" alone does not mean it applies.
            'applies_now' => $state === PromotionPeriod::ACTIVE && $applicable && ! $price->is_hidden,
            'applicable' => $applicable,
            'warnings' => $warnings,
            'lock_version' => $promotion->lock_version,
            'updated_at' => $promotion->updated_at?->toIso8601String(),
        ];
    }
}
