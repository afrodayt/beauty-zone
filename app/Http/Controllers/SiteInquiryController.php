<?php

namespace App\Http\Controllers;

use App\Http\Requests\Site\SiteInquiryRequest;
use App\Services\Site\InquiryConflictException;
use App\Services\Site\InquiryPriceChangedException;
use App\Services\Site\ServiceCatalog;
use App\Services\Site\SiteInquiryService;
use Illuminate\Http\JsonResponse;

/**
 * Accepts the public order form (JSON requests from the form; other clients get Laravel's defaults):
 * 201 saved, 200 the same attempt was already saved, 422 invalid or unavailable choice,
 * 409 price changed (nothing saved, new amount returned) or key reused for other data.
 */
class SiteInquiryController extends Controller
{
    public function store(SiteInquiryRequest $request, SiteInquiryService $inquiries): JsonResponse
    {
        try {
            $result = $inquiries->submit($request->payload());
        } catch (InquiryPriceChangedException $exception) {
            $price = $exception->price;

            return response()->json([
                'code' => 'price_changed',
                'message' => $exception->labelChanged
                    ? 'Vybraná položka cenníka sa medzičasom zmenila. Skontrolujte ju a potvrďte odoslanie.'
                    : 'Cena vybranej položky sa medzičasom zmenila. Skontrolujte novú sumu a potvrďte odoslanie.',
                'labelChanged' => $exception->labelChanged,
                'price' => [
                    'id' => $price['id'],
                    'label' => $price['label'],
                    'priceCents' => $price['price_cents'],
                    'priceFormatted' => ServiceCatalog::formatEuroCents($price['price_cents']),
                ],
            ], 409);
        } catch (InquiryConflictException) {
            return response()->json([
                'code' => 'idempotency_conflict',
                'message' => 'Túto žiadosť sme už prijali s pôvodnými údajmi. Ak chcete poslať zmenené údaje, odošlite formulár ešte raz – prijmeme ho ako novú žiadosť.',
            ], 409);
        }

        $inquiry = $result->inquiry;

        return response()->json([
            'code' => 'received',
            'inquiry' => [
                'serviceName' => $inquiry->service_name,
                'priceLabel' => $inquiry->price_label,
                'priceFormatted' => $inquiry->price_cents === null
                    ? null
                    : ServiceCatalog::formatEuroCents($inquiry->price_cents),
                'preferredDate' => $inquiry->preferred_date?->toDateString(),
            ],
        ], $result->replayed ? 200 : 201);
    }
}
