<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Service */
class ServiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'color' => $this->color,
            'duration_minutes' => $this->duration_minutes,
            'base_price' => (float) $this->base_price,
            'is_active' => $this->is_active,
            'is_retired' => $this->resource->trashed(),
            'required_device_id' => $this->required_device_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'revision' => $this->operationalRevision(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
