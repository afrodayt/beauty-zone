<?php

namespace App\Http\Resources\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/** @mixin \App\Models\Client */
class ClientResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'full_name' => $this->full_name,
            'phone' => $this->phone,
            'birth_date' => $this->birth_date?->toDateString(),
            'status' => $this->status->value,
            'notes' => $this->notes,
            'contraindications' => [
                'pregnancy' => $this->contra_pregnancy,
                'allergy' => $this->contra_allergy,
                'skin_damage' => $this->contra_skin_damage,
                'varicose' => $this->contra_varicose,
            ],
            'is_archived' => $this->resource->trashed(),
            'revision' => $this->profileRevision(),
            'last_visit_at' => array_key_exists('actual_last_visit_at', $this->resource->getAttributes())
                ? ($this->actual_last_visit_at === null ? null : CarbonImmutable::parse($this->actual_last_visit_at, 'UTC')->toIso8601String())
                : $this->last_visit_at?->toIso8601String(),
            'cohort' => $this->when(Gate::allows('manage-client-acquisition'), fn () => $this->cohort),
            'acquisition_source' => $this->when(Gate::allows('manage-client-acquisition'), fn () => $this->acquisition_source),
            'first_visit_at' => $this->actual_first_visit_at === null ? null : CarbonImmutable::parse($this->actual_first_visit_at, 'UTC')->toIso8601String(),
            'arrived_visits_count' => (int) ($this->arrived_visits_count ?? 0),
            'balance_eur' => round((float) ($this->balance_eur ?? 0), 2),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
