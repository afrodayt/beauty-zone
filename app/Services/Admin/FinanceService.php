<?php

namespace App\Services\Admin;

use App\Enums\VisitStatus;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class FinanceService
{
    /**
     * @return array<string, float|int>
     */
    public function summary(
        FinancePeriod $period,
        ?int $masterId = null,
        ?int $serviceId = null,
        ?int $deviceId = null
    ): array {
        $paymentsQuery = Payment::query()
            ->where('paid_at', '>=', $period->startUtc())->where('paid_at', '<', $period->endUtc());

        $revenue = (float) $paymentsQuery->sum('amount');
        $checksCount = (int) $paymentsQuery->count('id');
        $expenses = (float) Expense::query()
            ->where('date', '>=', $period->startDate())->where('date', '<', $period->endDate())
            ->sum('amount');

        $deviceRevenue = $this->applyVisitFilters(
            Visit::query()
                ->where('visit_status', VisitStatus::ARRIVED->value)
                ->whereNotNull('device_id')
                ->where('starts_at', '>=', $period->startUtc())->where('starts_at', '<', $period->endUtc()),
            $masterId,
            $serviceId,
            $deviceId
        )->sum('price');

        return [
            'revenue' => round($revenue, 2),
            'expenses' => round($expenses, 2),
            'profit' => round($revenue - $expenses, 2),
            'average_check' => round($checksCount > 0 ? $revenue / $checksCount : 0, 2),
            'device_revenue' => round((float) $deviceRevenue, 2),
            'checks_count' => $checksCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function reports(
        FinancePeriod $period,
        ?int $masterId = null,
        ?int $serviceId = null,
        ?int $deviceId = null
    ): array {
        $services = $this->applyVisitFilters(
            Visit::query()
                ->select([
                    'service_id',
                    DB::raw('COUNT(*) as visits_count'),
                    DB::raw('SUM(price) as revenue'),
                    DB::raw('SUM(CASE WHEN '.Visit::COVERED_SQL.' THEN price ELSE 0 END) as package_value'),
                ])
                ->where('visit_status', VisitStatus::ARRIVED->value)
                ->where('starts_at', '>=', $period->startUtc())->where('starts_at', '<', $period->endUtc())
                ->groupBy('service_id')
                ->with(['service' => static fn ($query) => $query->withTrashed()->select(['id', 'name', 'color'])]),
            $masterId,
            $serviceId,
            $deviceId
        )->get();

        $masters = $this->applyVisitFilters(
            Visit::query()
                ->select([
                    'master_id',
                    DB::raw('COUNT(*) as visits_count'),
                    DB::raw('SUM(price) as revenue'),
                    DB::raw('SUM(CASE WHEN '.Visit::COVERED_SQL.' THEN price ELSE 0 END) as package_value'),
                ])
                ->where('visit_status', VisitStatus::ARRIVED->value)
                ->where('starts_at', '>=', $period->startUtc())->where('starts_at', '<', $period->endUtc())
                ->groupBy('master_id')
                ->with('master:id,name,email'),
            $masterId,
            $serviceId,
            $deviceId
        )->get();

        $clients = $this->applyVisitFilters(
            Visit::query()
                ->select([
                    'client_id',
                    DB::raw('COUNT(*) as visits_count'),
                    // Charged to the balance: without the visits settled by a package.
                    DB::raw('SUM(CASE WHEN '.Visit::COVERED_SQL.' THEN 0 ELSE price END) as charges'),
                    DB::raw('SUM(CASE WHEN '.Visit::COVERED_SQL.' THEN price ELSE 0 END) as package_value'),
                ])
                ->where('visit_status', VisitStatus::ARRIVED->value)
                ->where('starts_at', '>=', $period->startUtc())->where('starts_at', '<', $period->endUtc())
                ->groupBy('client_id')
                ->with('client:id,full_name,phone'),
            $masterId,
            $serviceId,
            $deviceId
        )->get();

        // Each payment belongs to the salon's civil date, even when the UTC date differs.
        $dailyCents = [];
        foreach (Payment::query()
            ->where('paid_at', '>=', $period->startUtc())->where('paid_at', '<', $period->endUtc())
            ->select(['id', 'paid_at', 'amount'])->orderBy('id')->cursor() as $payment) {
            $date = $payment->paid_at->timezone(FinancePeriod::ZONE)->toDateString();
            $dailyCents[$date] = ($dailyCents[$date] ?? 0) + (int) round((float) $payment->amount * 100);
        }
        ksort($dailyCents);
        $daily = collect($dailyCents)->map(fn (int $cents, string $date): array => [
            'date' => $date,
            'revenue' => $cents / 100,
        ])->values();

        return [
            'services' => $services->map(function (Visit $visit): array {
                return [
                    'service_id' => $visit->service_id,
                    'service_name' => $visit->service?->name,
                    'color' => $visit->service?->color,
                    'visits_count' => (int) $visit->visits_count,
                    'revenue' => round((float) $visit->revenue, 2),
                    'package_value' => round((float) $visit->package_value, 2),
                ];
            }),
            'masters' => $masters->map(function (Visit $visit): array {
                return [
                    'master_id' => $visit->master_id,
                    'master_name' => $visit->master?->name,
                    'visits_count' => (int) $visit->visits_count,
                    'revenue' => round((float) $visit->revenue, 2),
                    'package_value' => round((float) $visit->package_value, 2),
                ];
            }),
            'clients' => $clients->map(function (Visit $visit) use ($period): array {
                return [
                    'client_id' => $visit->client_id,
                    'client_name' => $visit->client?->full_name,
                    'phone' => $visit->client?->phone,
                    'visits_count' => (int) $visit->visits_count,
                    'charges' => round((float) $visit->charges, 2),
                    'package_value' => round((float) $visit->package_value, 2),
                    'payments' => $this->clientPaymentsInPeriod((int) $visit->client_id, $period),
                ];
            }),
            'daily_finance' => $daily,
        ];
    }

    /**
     * Money for ordinary visits. A package payment is spent on its package, and a visit settled by that package is
     * not charged, so neither changes the balance. Rows without these marks (all the old ones) count as before.
     */
    public function clientBalance(int $clientId): float
    {
        $payments = (float) Payment::query()->where('client_id', $clientId)->whereNull('client_package_id')->sum('amount');
        $charges = (float) Visit::query()
            ->where('client_id', $clientId)
            ->where('visit_status', VisitStatus::ARRIVED->value)
            ->whereRaw('NOT '.Visit::COVERED_SQL)
            ->sum('price');

        return round($payments - $charges, 2);
    }

    private function clientPaymentsInPeriod(int $clientId, FinancePeriod $period): float
    {
        return round((float) Payment::query()->visibleToUser()
            ->where('client_id', $clientId)
            ->where('paid_at', '>=', $period->startUtc())->where('paid_at', '<', $period->endUtc())
            ->sum('amount'), 2);
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function applyVisitFilters(
        Builder $query,
        ?int $masterId = null,
        ?int $serviceId = null,
        ?int $deviceId = null
    ): Builder {
        return $query
            ->when($masterId !== null, static fn (Builder $builder): Builder => $builder->where('master_id', $masterId))
            ->when($serviceId !== null, static fn (Builder $builder): Builder => $builder->where('service_id', $serviceId))
            ->when($deviceId !== null, static fn (Builder $builder): Builder => $builder->where('device_id', $deviceId));
    }
}
