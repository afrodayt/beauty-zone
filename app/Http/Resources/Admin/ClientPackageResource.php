<?php

namespace App\Http\Resources\Admin;

use App\Models\PackageRedemption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\ClientPackage */
class ClientPackageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'client' => $this->whenLoaded('client', fn (): array => [
                'id' => $this->client->id,
                'full_name' => $this->client->full_name,
                'phone' => $this->client->phone,
                'is_archived' => $this->client->trashed(),
            ]),
            'package_template_id' => $this->package_template_id,
            'template' => $this->whenLoaded('template', fn (): array => [
                'id' => $this->template->id,
                'name' => $this->template->name,
            ]),
            // Null: not tied to a service, the package pays for any of them.
            'service' => $this->whenLoaded('template', fn (): ?array => $this->template->service?->only(['id', 'name'])),
            'name' => $this->name,
            'total_procedures' => $this->total_procedures,
            'remaining_procedures' => $this->remaining_procedures,
            'purchased_amount' => (float) $this->purchased_amount,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'status' => $this->status->value,
            'current_status' => $this->currentStatus()->value,
            'expires_soon' => $this->expiresSoon(),
            'revision' => $this->revision(),
            'redemptions' => $this->whenLoaded('redemptions', fn () => $this->redemptions
                ->sortByDesc('redeemed_at')->values()
                ->map(static fn (PackageRedemption $redemption): array => [
                    'id' => $redemption->id,
                    'procedures_deducted' => $redemption->procedures_deducted,
                    'redeemed_at' => $redemption->redeemed_at?->toIso8601String(),
                    'visit_id' => $redemption->visit_id,
                    'visit_deleted' => $redemption->visit?->trashed() ?? true,
                    'visit_status' => $redemption->visit?->visit_status->value,
                    'service_name' => $redemption->visit?->service?->name,
                ])),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
