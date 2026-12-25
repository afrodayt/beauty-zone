<?php

namespace App\Services\Admin;

use App\Enums\InquiryStatus;
use App\Enums\ShopReservationStatus;
use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Http\Middleware\EnsureShopTables;
use App\Models\ClientPackage;
use App\Models\ShopReservation;
use App\Models\SiteInquiry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * What needs attention today. Only reads; every number is the one of the page it links to, and there is no money here:
 * that is FinanceService.
 *
 * A section the user may not open is left out of the answer, not sent empty.
 */
class DashboardService
{
    /** Rows shown per section; the counts are always complete. */
    private const PREVIEW = 5;

    public function __construct(private readonly CalendarService $calendar) {}

    /**
     * @return array<string, mixed>
     */
    public function today(User $user): array
    {
        $now = CarbonImmutable::now(CalendarService::TIMEZONE);
        $gate = Gate::forUser($user);

        return [
            'date' => $now->toDateString(),
            'timezone' => CalendarService::TIMEZONE,
            'generated_at' => $now->utc()->toIso8601String(),
            'visits' => $this->visits($user, $now),
            ...($gate->allows('view-site-inquiries') ? ['inquiries' => $this->inquiries()] : []),
            ...($gate->allows('manage-shop') ? ['reservations' => $this->reservations()] : []),
            ...($gate->allows('manage-packages') ? ['packages' => [
                'expires_soon' => $this->packages(ClientPackage::STATE_EXPIRES_SOON),
                'used_unpaid' => $this->packages(ClientPackage::STATE_USED_UNPAID),
            ]] : []),
        ];
    }

    /**
     * The calendar's own day, so both always agree. Anyone but an administrator gets only their own visits.
     *
     * @return array<string, mixed>
     */
    private function visits(User $user, CarbonImmutable $now): array
    {
        $all = $user->role === UserRole::ADMIN;
        $events = $this->calendar->events('day', $now->toDateString(), $all ? null : $user->id)['events'];
        $counts = $events->countBy('visit_status');

        return [
            'scope' => $all ? 'all' : 'own',
            'total' => $events->count(),
            'status_counts' => collect(VisitStatus::values())
                ->mapWithKeys(static fn (string $status): array => [$status => $counts->get($status, 0)])->all(),
            'scheduled' => $events->where('visit_status', VisitStatus::SCHEDULED->value)
                ->map(static fn (array $event): array => [
                    ...$event,
                    // Over by the clock, but nobody has marked whether the client came.
                    'is_over' => CarbonImmutable::parse($event['ends_at'])->lte($now),
                ])->values()->all(),
        ];
    }

    /**
     * Nobody has answered yet; the longest waiting first.
     *
     * @return array<string, mixed>
     */
    private function inquiries(): array
    {
        $new = SiteInquiry::query()->where('status', InquiryStatus::NEW->value);

        return [
            'total' => $new->count(),
            'items' => $new->oldest()->orderBy('id')->limit(self::PREVIEW)
                ->get(['id', 'name', 'phone', 'service_name', 'preferred_date', 'created_at'])
                ->map(static fn (SiteInquiry $inquiry): array => [
                    ...$inquiry->only(['id', 'name', 'phone', 'service_name']),
                    'preferred_date' => $inquiry->preferred_date?->toDateString(),
                    'created_at' => $inquiry->created_at?->toIso8601String(),
                ])->all(),
        ];
    }

    /**
     * Not confirmed yet; the longest waiting first. Null until the shop migrations have run, as in EnsureShopTables.
     *
     * @return array<string, mixed>|null
     */
    private function reservations(): ?array
    {
        if (! EnsureShopTables::tablesExist()) {
            return null;
        }

        $pending = ShopReservation::query()->where('status', ShopReservationStatus::PENDING->value);

        return [
            'total' => $pending->count(),
            'items' => $pending->oldest()->orderBy('id')->limit(self::PREVIEW)
                ->get(['id', 'name', 'phone', 'product_title', 'quantity', 'created_at'])
                ->map(static fn (ShopReservation $reservation): array => [
                    ...$reservation->only(['id', 'name', 'phone', 'product_title', 'quantity']),
                    'created_at' => $reservation->created_at?->toIso8601String(),
                ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function packages(string $state): array
    {
        $packages = ClientPackage::query()->inState($state);

        return [
            'total' => $packages->count(),
            'items' => $packages->with('client:id,full_name,deleted_at')
                ->orderBy($state === ClientPackage::STATE_EXPIRES_SOON ? 'expires_at' : 'purchased_on')->orderBy('id')
                ->limit(self::PREVIEW)
                ->get()
                ->map(static fn (ClientPackage $package): array => [
                    ...$package->only(['id', 'client_id', 'name', 'total_procedures', 'remaining_procedures']),
                    'client_name' => $package->client?->full_name,
                    'expires_at' => $package->expires_at?->toIso8601String(),
                ])->all(),
        ];
    }
}
