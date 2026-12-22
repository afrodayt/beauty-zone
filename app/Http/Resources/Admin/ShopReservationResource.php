<?php

namespace App\Http\Resources\Admin;

use App\Enums\ShopReservationStatus;
use App\Http\Requests\Site\SiteInquiryRequest;
use App\Services\Site\ServiceCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What an admin sees of a reservation. The idempotency key and request hash are left out.
 * price_changed warns that the product no longer costs what the client confirmed.
 *
 * @mixin \App\Models\ShopReservation
 */
class ShopReservationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $product = $this->product;

        return [
            'id' => $this->id,
            'lock_version' => $this->lock_version,
            'status' => $this->status->value,
            'next_statuses' => array_column($this->status->next(), 'value'),
            'name' => $this->name,
            'phone' => $this->phone,
            'quantity' => $this->quantity,
            'product_title' => $this->product_title,
            'price_formatted' => ServiceCatalog::formatEuroCents($this->price_cents),
            'total_formatted' => ServiceCatalog::formatEuroCents($this->price_cents * $this->quantity),
            'price_changed' => $product->price_cents !== $this->price_cents,
            'current_price_cents' => $product->price_cents,
            'current_price_formatted' => ServiceCatalog::formatEuroCents($product->price_cents),
            'current_title' => $product->title,
            'available_quantity' => $product->availableQuantity(),
            'pickup_until' => $this->pickup_until?->toDateString(),
            // A reminder only: nothing expires by itself.
            'pickup_overdue' => $this->status === ShopReservationStatus::CONFIRMED
                && $this->pickup_until !== null
                && $this->pickup_until->toDateString() < SiteInquiryRequest::today()->toDateString(),
            'created_at' => $this->created_at?->toIso8601String(),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'handed_over_at' => $this->handed_over_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
        ];
    }
}
