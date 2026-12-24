<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ShopPhotoDeleteRequest;
use App\Http\Requests\Admin\ShopPhotoRequest;
use App\Http\Requests\Admin\ShopProductStoreRequest;
use App\Http\Requests\Admin\ShopProductUpdateRequest;
use App\Http\Requests\Admin\ShopStockRequest;
use App\Http\Resources\Admin\ShopProductResource;
use App\Models\ShopProduct;
use App\Services\Shop\ProductStock;
use App\Services\Shop\ShopRefusedException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Products of /kozmetika ("Товары"). Admins only (route gate). Hidden, never deleted.
 *
 * Products are looked up here, not by route model binding: binding would query the table before
 * EnsureShopTables could refuse the request on the old schema.
 */
class ShopProductController extends Controller
{
    public function index(): JsonResponse
    {
        $products = ShopProduct::query()->orderBy('title')->orderBy('id')->get();

        return ShopProductResource::collection($products)->response()->header('Cache-Control', 'no-store, private');
    }

    public function store(ShopProductStoreRequest $request): JsonResponse
    {
        // Read back before the commit: the answer is what this admin saved, never a later change by someone else.
        $product = DB::transaction(fn (): ShopProduct => ShopProduct::query()->create([
            ...$request->productValues(),
            'stock_quantity' => $request->integer('stock_quantity'),
        ])->refresh());

        return (new ShopProductResource($product))->response()->setStatusCode(201);
    }

    public function update(ShopProductUpdateRequest $request, string $product): JsonResponse
    {
        [$item, $saved] = DB::transaction(function () use ($request, $product): array {
            $item = ShopProduct::query()->lockForUpdate()->findOrFail((int) $product);

            // Saved only if nobody else changed the product since this admin loaded it.
            $saved = ShopProduct::query()
                ->whereKey($item->id)
                ->where('lock_version', $request->integer('lock_version'))
                ->increment('lock_version', 1, $request->productValues());

            // Read back while the row is still locked: the browser bases its next save on this version, so it
            // must be the one saved here, not a change someone else makes right after the commit.
            return [$item->refresh(), $saved === 1];
        }, 3);

        return $saved
            ? (new ShopProductResource($item))->response()
            : $this->refused($item, 'stale', 'Не сохранено: товар изменился, пока вы его редактировали.');
    }

    public function stock(ShopStockRequest $request, ProductStock $stock, string $product): JsonResponse
    {
        $id = (int) $product;

        try {
            $result = $stock->adjust(
                $id,
                strtolower($request->validated('idempotency_key')),
                $request->validated('operation'),
                $request->integer('quantity'),
                $request->integer('lock_version'),
            );
        } catch (ShopRefusedException $exception) {
            return $this->refused(ShopProduct::query()->findOrFail($id), $exception->reason, $exception->getMessage());
        }

        return (new ShopProductResource($result->product))
            ->additional(['adjustment' => [
                'stock_before' => $result->adjustment->stock_before,
                'stock_after' => $result->adjustment->stock_after,
                'replayed' => $result->replayed,
            ]])
            ->response();
    }

    public function storePhoto(ShopPhotoRequest $request, string $product): JsonResponse
    {
        // Checked before the file is written.
        $item = ShopProduct::query()->findOrFail((int) $product);

        // Random name; the extension comes from the file's content, not from the client.
        $path = $request->file('photo')->store(ShopProduct::PHOTO_DIRECTORY, ShopProduct::PHOTO_DISK);
        abort_if($path === false, 500, 'Не удалось сохранить фото на сервере.');

        return $this->replacePhoto($item->id, $request->validated('expected_photo'), $path);
    }

    public function destroyPhoto(ShopPhotoDeleteRequest $request, string $product): JsonResponse
    {
        return $this->replacePhoto((int) $product, $request->validated('expected_photo'), null);
    }

    /**
     * Replaces or removes the photo only if it is still the one the admin saw.
     */
    private function replacePhoto(int $id, ?string $expected, ?string $path): JsonResponse
    {
        [$item, $unused, $saved] = DB::transaction(function () use ($id, $expected, $path): array {
            $item = ShopProduct::query()->lockForUpdate()->findOrFail($id);
            $old = $item->photo_path;

            // Already removed, e.g. a repeat after a lost answer.
            if ($path === null && $old === null) {
                return [$item, null, true];
            }
            if ($item->photoId() !== $expected) {
                return [$item, $path, false];
            }
            $item->forceFill(['photo_path' => $path])->save();

            return [$item, $old, true];
        }, 3);

        // Only after the new path is saved: a failure leaves an unused file, never a missing photo.
        if ($unused !== null) {
            Storage::disk(ShopProduct::PHOTO_DISK)->delete($unused);
        }

        return $saved
            ? (new ShopProductResource($item))->response()
            : $this->refused($item, 'photo_changed', 'Фото не изменено: его уже заменили или удалили. Показано актуальное фото.');
    }

    private function refused(ShopProduct $product, string $code, string $message): JsonResponse
    {
        return response()->json([
            'code' => $code,
            'message' => $message,
            'item' => (new ShopProductResource($product->refresh()))->resolve(),
        ], 409);
    }
}
