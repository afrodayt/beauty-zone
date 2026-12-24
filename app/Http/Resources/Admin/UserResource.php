<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\User */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role?->value ?? $this->role,
            'is_bookable' => $this->is_bookable,
            'all_services' => $this->all_services,
            'service_ids' => $this->qualifiedServiceIds(),
            'booking_version' => $this->booking_version,
            'weekly_schedule' => $this->weekly_schedule,
            'schedule_exceptions' => $this->schedule_exceptions ?? [],
            'schedule_version' => $this->schedule_version,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
