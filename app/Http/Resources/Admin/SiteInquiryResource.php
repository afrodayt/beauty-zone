<?php

namespace App\Http\Resources\Admin;

use App\Services\Site\ServiceCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What an admin sees of a site inquiry. Internal fields (idempotency key, request hash,
 * catalog ids, updated_at) are deliberately left out.
 *
 * @mixin \App\Models\SiteInquiry
 */
class SiteInquiryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'service_name' => $this->service_name,
            'price_label' => $this->price_label,
            'price_formatted' => $this->price_cents === null
                ? null
                : ServiceCatalog::formatEuroCents($this->price_cents),
            // Only what was saved with the inquiry: set means its price was a promotion price.
            'regular_price_formatted' => $this->regular_price_cents === null
                ? null
                : ServiceCatalog::formatEuroCents($this->regular_price_cents),
            'preferred_date' => $this->preferred_date?->toDateString(),
            'comment' => $this->comment,
            'status' => $this->status->value,
            // The visit's own current status: a canceled or deleted visit does not reopen the inquiry.
            'visit' => $this->visit === null ? null : [
                'id' => $this->visit->id,
                'visit_status' => $this->visit->visit_status->value,
                'starts_at' => $this->visit->starts_at->toIso8601String(),
                'deleted' => $this->visit->trashed(),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
