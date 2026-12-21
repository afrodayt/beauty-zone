<?php

namespace App\Http\Resources\Admin;

use App\Services\Site\ServiceCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\SitePrice */
class SitePriceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'service_id' => $this->service_id,
            'label' => $this->label,
            'price_cents' => $this->price_cents,
            // For the edit field: "45.50", no floating point.
            'price' => sprintf('%d.%02d', intdiv($this->price_cents, 100), $this->price_cents % 100),
            // Exactly as the Cenník shows it.
            'price_formatted' => ServiceCatalog::formatEuroCents($this->price_cents),
            'is_hidden' => $this->is_hidden,
            'sort_order' => $this->sort_order,
            'lock_version' => $this->lock_version,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
