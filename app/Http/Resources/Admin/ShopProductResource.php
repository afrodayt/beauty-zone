<?php

namespace App\Http\Resources\Admin;

use App\Services\Site\ServiceCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\ShopProduct */
class ShopProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'photo_id' => $this->photoId(),
            'photo_url' => $this->photoUrl(),
            'price_cents' => $this->price_cents,
            // For the edit field: "45.50", no floating point.
            'price' => sprintf('%d.%02d', intdiv($this->price_cents, 100), $this->price_cents % 100),
            'price_formatted' => ServiceCatalog::formatEuroCents($this->price_cents),
            'stock_quantity' => $this->stock_quantity,
            'held_quantity' => $this->held_quantity,
            'available_quantity' => $this->availableQuantity(),
            'is_published' => $this->is_published,
            'lock_version' => $this->lock_version,
        ];
    }
}
