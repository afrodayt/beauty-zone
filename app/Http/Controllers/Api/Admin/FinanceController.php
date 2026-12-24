<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\ExpenseResource;
use App\Http\Resources\Admin\PaymentResource;
use App\Models\Expense;
use App\Models\Payment;
use App\Services\Admin\FinancePeriod;
use App\Services\Admin\FinanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinanceController extends Controller
{
    public function __construct(private readonly FinanceService $financeService) {}

    public function index(Request $request): JsonResponse
    {
        $period = FinancePeriod::fromRequest($request);

        $summary = $this->financeService->summary($period);
        $payments = Payment::query()
            ->with('client:id,full_name,phone')
            ->where('paid_at', '>=', $period->startUtc())->where('paid_at', '<', $period->endUtc())
            ->latest('paid_at')->orderByDesc('id')
            ->limit(50)
            ->get();
        $expenses = Expense::query()
            ->where('date', '>=', $period->startDate())->where('date', '<', $period->endDate())
            ->latest('date')->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json([
            'period' => $period->data(),
            'summary' => $summary,
            'payments' => PaymentResource::collection($payments),
            'payments_total' => $summary['checks_count'],
            'expenses' => ExpenseResource::collection($expenses),
            'expenses_total' => Expense::query()->where('date', '>=', $period->startDate())->where('date', '<', $period->endDate())->count(),
        ]);
    }
}
