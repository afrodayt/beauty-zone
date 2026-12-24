<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ExpenseStoreRequest;
use App\Http\Requests\Admin\ExpenseUpdateRequest;
use App\Http\Resources\Admin\ExpenseResource;
use App\Models\Expense;
use App\Services\Admin\LedgerIntent;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class ExpenseController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        if ($from !== null && $to !== null && $from > $to) {
            throw ValidationException::withMessages(['to' => ['Неверный период.']]);
        }

        $expenses = Expense::query()
            ->when($request->filled('type'), static fn ($query): mixed => $query->where('type', (string) $request->string('type')))
            ->when($from !== null, static fn ($query): mixed => $query->where('date', '>=', $from))
            ->when($to !== null, static fn ($query): mixed => $query->where('date', '<', CarbonImmutable::parse($to)->addDay()->toDateString()))
            ->latest('date')
            ->paginate((int) $request->integer('per_page', 20));

        return ExpenseResource::collection($expenses);
    }

    public function store(ExpenseStoreRequest $request): ExpenseResource
    {
        $data = $request->validated();
        $expense = LedgerIntent::create(Expense::class, strtolower($data['idempotency_key']), [
            'type' => $data['type'],
            'amount' => number_format((float) $data['amount'], 2, '.', ''),
            'date' => $data['date'],
            'note' => $data['note'] ?? null,
        ]);

        return new ExpenseResource($expense);
    }

    public function show(Expense $expense): ExpenseResource
    {
        return new ExpenseResource($expense);
    }

    public function update(ExpenseUpdateRequest $request, Expense $expense): ExpenseResource
    {
        $expense->fill([
            ...$request->validated(),
            'date' => CarbonImmutable::parse((string) $request->input('date'))->toDateString(),
        ]);
        $expense->save();

        return new ExpenseResource($expense);
    }

    public function destroy(Expense $expense): JsonResponse
    {
        $expense->delete();

        return response()->json(['message' => 'Expense deleted']);
    }
}
