<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SitePriceReorderRequest;
use App\Http\Requests\Admin\SitePriceStoreRequest;
use App\Http\Requests\Admin\SitePriceUpdateRequest;
use App\Http\Resources\Admin\SitePriceResource;
use App\Models\SitePrice;
use App\Services\Site\ServiceCatalog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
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

        // A new item goes to the end of its service. The service's rows are locked, so a reorder
        // saved at the same moment cannot interleave with it (a deadlock between two saves is retried).
        // The id is made from the service and the label once; a concurrent save of the same label gets the next suffix.
        for ($attempt = 1; ; $attempt++) {
            try {
                $price = DB::transaction(function () use ($request, $serviceId): ?SitePrice {
                    // Plain locking read (an aggregate with FOR UPDATE is not portable).
                    $orders = SitePrice::query()->where('service_id', $serviceId)->ordered()
                        ->lockForUpdate()->pluck('sort_order', 'id');

                    // Every item of a service is sent when it is reordered, so their number is limited.
                    if ($orders->count() >= SitePriceReorderRequest::ITEMS_MAX) {
                        return null;
                    }

                    $last = (int) $orders->max();
                    // No room left at the end: renumber the service in its current order first.
                    if ($last + 10 > SitePriceStoreRequest::SORT_ORDER_MAX) {
                        $last = 0;
                        foreach ($orders->keys() as $id) {
                            $last += 10;
                            SitePrice::query()->whereKey($id)->toBase()->update(['sort_order' => $last]);
                        }
                    }

                    return SitePrice::query()->create([
                        'id' => $this->newId($serviceId, $request->validated('label')),
                        'service_id' => $serviceId,
                        'label' => $request->validated('label'),
                        'price_cents' => $request->priceCents(),
                        'is_hidden' => $request->boolean('is_hidden'),
                        'sort_order' => $last + 10,
                    ]);
                }, 3);
                break;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }
            }
        }

        if ($price === null) {
            return response()->json([
                'message' => 'В этой услуге уже '.SitePriceReorderRequest::ITEMS_MAX.' позиций — скройте ненужные вместо добавления новых.',
                'errors' => ['service_id' => ['В этой услуге уже '.SitePriceReorderRequest::ITEMS_MAX.' позиций — скройте ненужные вместо добавления новых.']],
            ], 422);
        }

        return (new SitePriceResource($price->refresh()))->response()->setStatusCode(201);
    }

    /**
     * Saves the order of one service's items in one transaction. Only sort_order changes:
     * labels, prices, visibility and lock_version are left alone, so unsaved edits of an item stay valid.
     */
    public function reorder(SitePriceReorderRequest $request): JsonResponse
    {
        $serviceId = $request->validated('service_id');
        $ids = $request->ids();

        // A deadlock with a concurrent save is retried.
        return DB::transaction(function () use ($request, $serviceId, $ids): JsonResponse {
            $current = SitePrice::query()->where('service_id', $serviceId)->ordered()->lockForUpdate()->get();
            $currentIds = $current->modelKeys();

            // Items are never deleted and never move to another service: an id outside this service is a bad request.
            $foreign = array_values(array_diff($ids, $currentIds));
            if ($foreign !== []) {
                return response()->json([
                    'message' => 'В порядке есть позиции другой услуги или несуществующие позиции. Обновите страницу.',
                    'errors' => ['ids' => ['В порядке есть позиции другой услуги или несуществующие позиции. Обновите страницу.']],
                ], 422);
            }

            // Someone else added an item or saved another order since this admin loaded the list.
            if ($currentIds !== $request->expectedIds()) {
                return response()->json([
                    'code' => 'stale',
                    'message' => 'Порядок этой услуги уже изменили в другом окне. Загружен актуальный порядок — переместите позицию ещё раз.',
                    'items' => SitePriceResource::collection($current)->resolve(),
                ], 409);
            }

            $byId = $current->keyBy(fn (SitePrice $price): string => $price->getKey());
            foreach ($ids as $index => $id) {
                $sortOrder = ($index + 1) * 10;
                if ($byId[$id]->sort_order !== $sortOrder) {
                    // toBase(): only the position changes, not even updated_at.
                    SitePrice::query()->whereKey($id)->toBase()->update(['sort_order' => $sortOrder]);
                }
            }

            $saved = SitePrice::query()->where('service_id', $serviceId)->ordered()->get();

            return response()->json(['items' => SitePriceResource::collection($saved)->resolve()]);
        }, 3);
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
