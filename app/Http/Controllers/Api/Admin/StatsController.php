<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\FinancePeriod;
use App\Services\Admin\FinanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StatsController extends Controller
{
    public function __construct(private readonly FinanceService $financeService) {}

    public function index(Request $request): JsonResponse
    {
        $period = FinancePeriod::fromRequest($request);

        $masterId = $request->filled('master_id') ? (int) $request->integer('master_id') : null;
        $serviceId = $request->filled('service_id') ? (int) $request->integer('service_id') : null;
        $deviceId = $request->filled('device_id') ? (int) $request->integer('device_id') : null;

        return response()->json([
            'period' => $period->data(),
            'summary' => $this->financeService->summary($period, $masterId, $serviceId, $deviceId),
            'reports' => $this->financeService->reports($period, $masterId, $serviceId, $deviceId),
        ]);
    }
}
