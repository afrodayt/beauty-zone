<?php

namespace Tests\Concerns;

use App\Enums\UserRole;
use App\Models\Service;
use App\Models\User;

/** Synthetic capacity for tests that focus on price, form validation or inquiry snapshots. */
trait UsesPublicInquiryCapacity
{
    protected function usePublicInquiryCapacity(): void
    {
        User::factory()->create(['role' => UserRole::MASTER]);
        foreach (['hifu', 'peeling'] as $code) {
            Service::query()->create([
                'name' => $code, 'code' => $code, 'duration_minutes' => 30, 'base_price' => 10, 'is_active' => true,
            ]);
        }
    }
}
