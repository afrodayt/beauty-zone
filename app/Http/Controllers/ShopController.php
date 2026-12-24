<?php

namespace App\Http\Controllers;

use App\Http\Requests\Site\ShopReservationRequest;
use App\Models\ShopProduct;
use App\Services\Shop\ProductChangedException;
use App\Services\Shop\ReservationConflictException;
use App\Services\Shop\ReservationRequests;
use App\Services\Site\ServiceCatalog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cosmetics showcase and pickup requests. Visitors see only whether a product is available, never stock numbers.
 */
class ShopController extends Controller
{
    public function index(ServiceCatalog $catalog): View
    {
        $products = ShopProduct::query()->where('is_published', true)->orderBy('title')->orderBy('id')->get();

        return view('site', [
            'title' => 'Kozmetika | Beauty Zone Poprad',
            'description' => 'Kozmetika v salóne Beauty Zone v Poprade s nezáväznou rezerváciou na osobný odber. Nákup a platba iba v salóne.',
            'pageData' => [
                'page' => 'shop',
                'catalog' => $catalog->publicCatalog(),
                'shop' => [
                    'submitUrl' => route('site.shop.reserve', absolute: false),
                    'quantityMax' => ShopReservationRequest::QUANTITY_MAX,
                    'products' => $products->map(static fn (ShopProduct $product): array => [
                        ...self::summary($product),
                        'description' => $product->description,
                        'photoUrl' => $product->photoUrl(),
                        'available' => $product->availableQuantity() > 0,
                    ])->all(),
                ],
            ],
        ]);
    }

    /**
     * 201 saved, 200 the same attempt was already saved, 422 invalid or unavailable,
     * 409 product changed (nothing saved, current title and price returned) or key reused for other data.
     */
    public function reserve(ShopReservationRequest $request, ReservationRequests $requests): JsonResponse
    {
        try {
            $result = $requests->submit($request->payload());
        } catch (ProductChangedException $exception) {
            return response()->json([
                'code' => 'product_changed',
                'message' => $exception->titleChanged
                    ? 'Produkt sa medzičasom zmenil. Skontrolujte ho a potvrďte odoslanie.'
                    : 'Cena produktu sa medzičasom zmenila. Skontrolujte novú sumu a potvrďte odoslanie.',
                'product' => self::summary($exception->product),
            ], 409);
        } catch (ReservationConflictException) {
            return response()->json([
                'code' => 'idempotency_conflict',
                'message' => 'Túto žiadosť sme už prijali s pôvodnými údajmi. Ak chcete poslať zmenené údaje, odošlite formulár ešte raz – prijmeme ho ako novú žiadosť.',
            ], 409);
        }

        $reservation = $result->reservation;

        return response()->json([
            'code' => 'received',
            'reservation' => [
                'productTitle' => $reservation->product_title,
                'quantity' => $reservation->quantity,
                'priceFormatted' => ServiceCatalog::formatEuroCents($reservation->price_cents),
                'totalFormatted' => ServiceCatalog::formatEuroCents($reservation->price_cents * $reservation->quantity),
            ],
        ], $result->replayed ? 200 : 201);
    }

    /**
     * The current photo of a published product; admins also see photos of hidden ones.
     */
    public function photo(Request $request, string $product, string $file): Response
    {
        $item = ShopProduct::query()->find((int) $product);
        abort_if($item === null || $item->photoId() !== $file, 404);
        abort_unless($item->is_published || Gate::allows('manage-shop'), 404);

        $disk = Storage::disk(ShopProduct::PHOTO_DISK);
        abort_unless($disk->exists($item->photo_path), 404);

        // A photo of a hidden product is never stored by the browser: it must not outlive the admin's session.
        // A public one may be stored, but is checked here before every use, so it disappears once unpublished.
        $response = $disk->response($item->photo_path, null, [
            'Cache-Control' => $item->is_published ? 'private, no-cache' : 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        if ($item->is_published) {
            // Every uploaded photo has its own file name. Unchanged: 304 without the file.
            $response->setEtag($file)->isNotModified($request);
        }

        return $response;
    }

    /**
     * @return array{id: int, title: string, priceCents: int, priceFormatted: string}
     */
    private static function summary(ShopProduct $product): array
    {
        return [
            'id' => $product->id,
            'title' => $product->title,
            'priceCents' => $product->price_cents,
            'priceFormatted' => ServiceCatalog::formatEuroCents($product->price_cents),
        ];
    }
}
