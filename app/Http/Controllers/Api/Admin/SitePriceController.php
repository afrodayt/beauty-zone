<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SitePriceStoreRequest;
use App\Http\Requests\Admin\SitePriceUpdateRequest;
use App\Http\Resources\Admin\SitePriceResource;
use App\Models\SitePrice;
use App\Services\Site\ServiceCatalog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * Public price list in the admin ("Услуги и цены"). Admins only (route gate).
 *
 * The site reads the same table through ServiceCatalog, so a save shows up in the Cenník and
 * the order form at once. Items are hidden rather than deleted: inquiries and links keep their ids.
 */
class SitePriceController extends Controller
{
    public function index(ServiceCatalog $catalog): JsonResponse
    {
        $services = array_map(static fn (array $service): array => [
            'id' => $service['id'],
            'name' => $service['name'],
            'pricing_url' => $service['pricingUrl'],
        ], $catalog->publicCatalog()['services']);

        return response()->json([
            'services' => $services,
            'items' => SitePriceResource::collection(SitePrice::query()->ordered()->get())->resolve(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(SitePriceStoreRequest $request): JsonResponse
    {
        $serviceId = $request->validated('service_id');
        $sortOrder = $request->validated('sort_order')
            ?? (int) SitePrice::query()->where('service_id', $serviceId)->max('sort_order') + 10;

        // The id is made from the service and the label once; a concurrent save of the same label gets the next suffix.
        for ($attempt = 1; ; $attempt++) {
            try {
                $price = SitePrice::query()->create([
                    'id' => $this->newId($serviceId, $request->validated('label')),
                    'service_id' => $serviceId,
                    'label' => $request->validated('label'),
                    'price_cents' => $request->priceCents(),
                    'is_hidden' => $request->boolean('is_hidden'),
                    'sort_order' => min($sortOrder, SitePriceStoreRequest::SORT_ORDER_MAX),
                ]);
                break;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }
            }
        }

        return (new SitePriceResource($price->refresh()))->response()->setStatusCode(201);
    }

    // The id is looked up here, not by route model binding: binding would query the table before
    // EnsureSitePricesTable could refuse the request on the old schema.
    public function update(SitePriceUpdateRequest $request, string $sitePrice): JsonResponse
    {
        $sitePrice = SitePrice::query()->findOrFail($sitePrice);

        // Saved only if nobody else saved the item since this admin loaded it.
        $saved = SitePrice::query()
            ->whereKey($sitePrice->getKey())
            ->where('lock_version', $request->integer('lock_version'))
            ->increment('lock_version', 1, [
                'label' => $request->validated('label'),
                'price_cents' => $request->priceCents(),
                'is_hidden' => $request->boolean('is_hidden'),
                'sort_order' => $request->integer('sort_order'),
            ]);

        $current = new SitePriceResource($sitePrice->refresh());

        if ($saved === 0) {
            return response()->json([
                'code' => 'stale',
                'message' => 'Эту позицию уже изменили в другом окне. Загружены актуальные данные — проверьте их и сохраните ещё раз.',
                'item' => $current->resolve(),
            ], 409);
        }

        return $current->response();
    }

    /**
     * "hifu" + "Tvár a krk" → "hifu-tvar-a-krk"; taken ids get "-2", "-3", …
     */
    private function newId(string $serviceId, string $label): string
    {
        $slug = Str::slug($label);
        $base = $slug === '' ? $serviceId : $serviceId.'-'.$slug;
        // Room for a suffix within the id limit the order form and site_inquiries accept.
        $base = rtrim(substr($base, 0, ServiceCatalog::ID_MAX - 6), '-');

        $id = $base;
        for ($suffix = 2; SitePrice::query()->whereKey($id)->exists(); $suffix++) {
            $id = $base.'-'.$suffix;
        }

        return $id;
    }
}
