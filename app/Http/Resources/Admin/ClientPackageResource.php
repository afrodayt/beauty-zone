<?php

namespace App\Http\Resources\Admin;

use App\Models\PackageOperation;
use App\Models\PackageRedemption;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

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
            // Null: an old package sold without a service.
            'service' => ($this->service ?? $this->template?->service)?->only(['id', 'name']),
            'name' => $this->name,
            'total_procedures' => $this->total_procedures,
            'remaining_procedures' => $this->remaining_procedures,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'status' => $this->status->value,
            'current_status' => $this->currentStatus()->value,
            'expires_soon' => $this->expiresSoon(),
            'revision' => $this->revision(),
            ...$this->managed(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Money and history, for administrators only.
     *
     * @return array<string, mixed>
     */
    private function managed(): array
    {
        if (Gate::denies('manage-packages') || ! $this->relationLoaded('operations')) {
            return [];
        }

        return [
            'purchased_amount' => (float) $this->purchased_amount,
            'purchased_on' => $this->purchased_on?->toDateString(),
            'validity_days' => $this->validity_days,
            'payment_state' => $this->paymentState(),
            'payment' => $this->payment ? [
                'id' => $this->payment->id,
                'paid_at' => $this->payment->paid_at?->toIso8601String(),
                'payment_method' => $this->payment->payment_method->value,
            ] : null,
            'deducted_by_visits' => $this->redemptions->sum('procedures_deducted'),
            'history' => $this->history(),
        ];
    }

    /**
     * The append-only log, newest first, and the deductions made before it existed.
     */
    private function history(): Collection
    {
        $logged = $this->operations->where('type', PackageOperation::DEDUCTED)->pluck('package_redemption_id')->all();
        $before = static fn (int $id, int $procedures, int $visitId, ?DateTimeInterface $startsAt, ?string $service, ?DateTimeInterface $recordedAt): array => [
            'key' => "r{$id}",
            'type' => PackageOperation::DEDUCTED,
            'procedures' => -$procedures,
            'remaining_after' => null,
            'visit_id' => $visitId,
            'visit_starts_at' => $startsAt?->format(DATE_ATOM),
            'service_name' => $service,
            'note' => 'Списано до ведения журнала, автор не записан',
            'user_name' => null,
            'created_at' => $recordedAt?->format(DATE_ATOM),
        ];
        $old = $this->redemptions->toBase()->whereNotIn('id', $logged)
            ->map(static fn (PackageRedemption $row): array => $before(
                $row->id, $row->procedures_deducted, $row->visit_id, $row->redeemed_at, $row->visit?->service?->name, $row->created_at
            ))
            // Returned since: the row is gone, its return holds the copy.
            ->concat($this->operations->toBase()->where('type', PackageOperation::RETURNED)->whereNotIn('package_redemption_id', $logged)
                ->map(static fn (PackageOperation $row): array => $before(
                    $row->package_redemption_id, $row->procedures, $row->visit_id, $row->visit_starts_at, $row->service_name, $row->deducted_at
                )))
            ->sortByDesc('visit_starts_at');

        return $this->operations->sortByDesc('id')->map(static fn (PackageOperation $operation): array => [
            'key' => "o{$operation->id}",
            ...$operation->only(['type', 'procedures', 'remaining_after', 'visit_id', 'service_name', 'note', 'user_name']),
            'visit_starts_at' => $operation->visit_starts_at?->toIso8601String(),
            'created_at' => $operation->created_at?->toIso8601String(),
        ])->values()->concat($old->values());
    }
}
