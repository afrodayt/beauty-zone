<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SitePromotionStateRequest;
use App\Http\Requests\Admin\SitePromotionStoreRequest;
use App\Http\Requests\Admin\SitePromotionUpdateRequest;
use App\Http\Resources\Admin\SitePromotionResource;
use App\Models\SitePrice;
use App\Models\SitePromotion;
use App\Services\Admin\PromotionBusyException;
use App\Services\Admin\PromotionKeyUsedException;
use App\Services\Admin\PromotionPriceChangedException;
use App\Services\Admin\PromotionStaleException;
use App\Services\Admin\SitePromotionService;
use App\Services\Site\PromotionPeriod;
use App\Services\Site\ServiceCatalog;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;

/**
 * Promotions of public price items in the admin ("Акции"). Admins only (route gate).
 *
 * The site shows a promotion while it applies (PromotionPricing). Promotions are switched off, never deleted.
 */
class SitePromotionController extends Controller
{
    // List order: what is on now first, then what comes next, then the rest.
    private const STATE_ORDER = [
        PromotionPeriod::ACTIVE => 0,
        PromotionPeriod::SCHEDULED => 1,
        SitePromotion::DISABLED => 2,
        PromotionPeriod::ENDED => 3,
    ];

    public function index(ServiceCatalog $catalog): JsonResponse
    {
        $now = CarbonImmutable::now();
        $names = $this->serviceNames($catalog);

        $prices = SitePrice::query()->ordered()->get()
            ->filter(static fn (SitePrice $price): bool => isset($names[$price->service_id]))
            // Catalog order of services, then the price list order within a service.
            ->sortBy(static fn (SitePrice $price): int => array_search($price->service_id, array_keys($names), true))
            ->values()
            ->map(fn (SitePrice $price): array => $this->presentPrice($price, $names));

        $promotions = SitePromotion::query()->with('price')->get()
            ->sort(function (SitePromotion $a, SitePromotion $b) use ($now): int {
                return [self::STATE_ORDER[$a->stateAt($now)], $a->starts_on, -$a->id]
                    <=> [self::STATE_ORDER[$b->stateAt($now)], $b->starts_on, -$b->id];
            })
            ->values()
            ->map(fn (SitePromotion $promotion): array => $this->present($promotion, $now, $names));

        return response()->json([
            'timezone' => PromotionPeriod::TIMEZONE,
            'today' => PromotionPeriod::localDate($now),
            // The next salon-local midnight: states (active, ended) can change only then; the editor reloads at that moment.
            'next_boundary' => PromotionPeriod::nextBoundaryAfter($now)->toIso8601String(),
            'now' => $now->toIso8601String(),
            'max_end' => $now->setTimezone(PromotionPeriod::TIMEZONE)->addYears(SitePromotionService::HORIZON_YEARS)->toDateString(),
            'prices' => $prices->all(),
            'items' => $promotions->all(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(SitePromotionStoreRequest $request, SitePromotionService $promotions, ServiceCatalog $catalog): JsonResponse
    {
        return $this->saved($catalog, fn (): SitePromotion => $promotions->create(
            (string) $request->validated('price_id'),
            $request->promotion(),
            strtolower((string) $request->validated('idempotency_key')),
        ));
    }

    // The id is looked up by the service, not by route model binding: binding would query the table before
    // EnsureSitePromotionsTable could refuse the request on the old schema.
    public function update(SitePromotionUpdateRequest $request, SitePromotionService $promotions, ServiceCatalog $catalog, string $sitePromotion): JsonResponse
    {
        return $this->saved($catalog, fn (): SitePromotion => $promotions->update(
            $this->id($sitePromotion),
            $request->promotion(),
            $request->integer('lock_version'),
        ));
    }

    public function disable(SitePromotionStateRequest $request, SitePromotionService $promotions, ServiceCatalog $catalog, string $sitePromotion): JsonResponse
    {
        return $this->saved($catalog, fn (): SitePromotion => $promotions->setEnabled(
            $this->id($sitePromotion), false, $request->integer('lock_version')
        ));
    }

    public function enable(SitePromotionStateRequest $request, SitePromotionService $promotions, ServiceCatalog $catalog, string $sitePromotion): JsonResponse
    {
        return $this->saved($catalog, fn (): SitePromotion => $promotions->setEnabled(
            $this->id($sitePromotion), true, $request->integer('lock_version'), $request->integer('expected_regular_price_cents')
        ));
    }

    /**
     * Runs a save and answers with the promotion as it is now. The state is computed after the save:
     * the service reads its own clock under the locks. 201 only for a new promotion: a repeated "create"
     * gets the promotion saved by the first request with 200.
     *
     * @param  callable(): SitePromotion  $save
     */
    private function saved(ServiceCatalog $catalog, callable $save): JsonResponse
    {
        try {
            $promotion = $save();
        } catch (PromotionStaleException $exception) {
            return response()->json([
                'code' => 'stale',
                'message' => 'Эту акцию уже изменили в другом окне. Сравните свои значения с сохранёнными и сохраните ещё раз.',
                'item' => $this->present($exception->current, CarbonImmutable::now(), $this->serviceNames($catalog)),
            ], 409);
        } catch (PromotionPriceChangedException $exception) {
            $names = $this->serviceNames($catalog);

            return response()->json([
                'code' => 'regular_price_changed',
                'message' => 'Не сохранено: обычную цену этой позиции только что изменили, теперь она od '
                    .ServiceCatalog::formatEuroCents($exception->price->price_cents).'. Проверьте скидку и сохраните ещё раз.',
                'price' => $this->presentPrice($exception->price, $names),
                'item' => $exception->promotion === null ? null : $this->present($exception->promotion, CarbonImmutable::now(), $names),
            ], 409);
        } catch (PromotionKeyUsedException) {
            return response()->json([
                'code' => 'key_used',
                'message' => 'Из этой формы уже создана акция с другими данными. Обновите список и проверьте её.',
            ], 409);
        } catch (PromotionBusyException) {
            return response()->json([
                'code' => 'busy',
                'message' => 'Не сохранено: эту позицию в этот момент сохраняют в другом окне. Обновите список и попробуйте ещё раз.',
            ], 409);
        }

        return response()->json(['data' => $this->present($promotion, CarbonImmutable::now(), $this->serviceNames($catalog))], $promotion->wasRecentlyCreated ? 201 : 200);
    }

    private function id(string $value): int
    {
        abort_unless(ctype_digit($value) && strlen($value) <= 18, 404);

        return (int) $value;
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private function presentPrice(SitePrice $price, array $names): array
    {
        return [
            'id' => $price->id,
            'service_id' => $price->service_id,
            'service_name' => $names[$price->service_id] ?? null,
            'label' => $price->label,
            'price_cents' => $price->price_cents,
            'price_formatted' => ServiceCatalog::formatEuroCents($price->price_cents),
            'is_hidden' => $price->is_hidden,
        ];
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private function present(SitePromotion $promotion, CarbonInterface $now, array $names): array
    {
        $promotion->loadMissing('price');

        return (new SitePromotionResource($promotion, $now, $names))->resolve();
    }

    /**
     * @return array<string, string>
     */
    private function serviceNames(ServiceCatalog $catalog): array
    {
        return array_column($catalog->publicCatalog()['services'], 'name', 'id');
    }
}
