<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PaymentStoreRequest;
use App\Http\Requests\Admin\PaymentUpdateRequest;
use App\Http\Resources\Admin\PaymentResource;
use App\Models\Client;
use App\Models\Payment;
use App\Models\Visit;
use App\Services\Admin\FinancePeriod;
use App\Services\Admin\LedgerIntent;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'client_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        if (isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to']) {
            throw ValidationException::withMessages(['to' => ['Неверный период.']]);
        }
        $fromUtc = isset($filters['from']) ? CarbonImmutable::parse($filters['from'], FinancePeriod::ZONE)->utc() : null;
        $toUtc = isset($filters['to']) ? CarbonImmutable::parse($filters['to'], FinancePeriod::ZONE)->addDay()->utc() : null;

        $payments = Payment::query()
            ->with('client:id,full_name,phone')
            ->when($request->filled('client_id'), static fn ($query): mixed => $query->where('client_id', (int) $request->integer('client_id')))
            ->when($fromUtc !== null, static fn ($query): mixed => $query->where('paid_at', '>=', $fromUtc))
            ->when($toUtc !== null, static fn ($query): mixed => $query->where('paid_at', '<', $toUtc))
            ->latest('paid_at')
            ->paginate((int) $request->integer('per_page', 20));

        return PaymentResource::collection($payments);
    }

    public function store(PaymentStoreRequest $request): PaymentResource
    {
        $data = $this->attributes($request);
        $payment = LedgerIntent::create(Payment::class, strtolower($request->validated('idempotency_key')), $data,
            fn () => $this->lockLink($data['client_id'], $data['visit_id'], false));

        return new PaymentResource($payment->load('client:id,full_name,phone'));
    }

    public function show(Payment $payment): PaymentResource
    {
        return new PaymentResource($payment->load('client:id,full_name,phone'));
    }

    public function update(PaymentUpdateRequest $request, Payment $payment): PaymentResource
    {
        $data = $this->attributes($request);
        // Existing money cannot be silently moved to another client or visit. Corrections can
        // change the amount/date/method/note, while the link is revalidated under the same locks.
        $expectedClient = $payment->client_id;
        $expectedVisit = $payment->visit_id;
        if ($data['client_id'] !== $expectedClient || $data['visit_id'] !== $expectedVisit) {
            throw ValidationException::withMessages(['client_id' => ['Нельзя переносить существующий платеж другому клиенту или визиту.']]);
        }

        $payment = DB::transaction(function () use ($data, $payment, $expectedClient, $expectedVisit): Payment {
            $this->lockLink($expectedClient, $expectedVisit, true);
            $fresh = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            abort_if($fresh->client_id !== $expectedClient || $fresh->visit_id !== $expectedVisit, 409);
            $fresh->fill($data)->saveOrFail();

            return $fresh;
        }, 3);

        return new PaymentResource($payment->load('client:id,full_name,phone'));
    }

    private function attributes(PaymentStoreRequest $request): array
    {
        $data = $request->validated();

        return [
            'client_id' => (int) $data['client_id'],
            'visit_id' => isset($data['visit_id']) ? (int) $data['visit_id'] : null,
            'amount' => number_format((float) $data['amount'], 2, '.', ''),
            'payment_method' => $data['payment_method'],
            'paid_at' => CarbonImmutable::parse($data['paid_at'])->utc()->toDateTimeString(),
            'note' => $data['note'] ?? null,
        ];
    }

    private function lockLink(int $clientId, ?int $visitId, bool $historical): void
    {
        // VisitService locks resources, clients, visits, then payments. Follow that order.
        $client = Client::withTrashed()->lockForUpdate()->find($clientId);
        if ($client === null || (! $historical && $client->trashed())) {
            throw ValidationException::withMessages(['client_id' => ['Клиент архивирован или не найден.']]);
        }

        if ($visitId !== null) {
            $visit = Visit::withTrashed()->lockForUpdate()->find($visitId);
            if ($visit === null || (! $historical && $visit->trashed()) || $visit->client_id !== $clientId) {
                throw ValidationException::withMessages(['visit_id' => ['Визит не принадлежит этому клиенту или удалён.']]);
            }
        }
    }

    public function destroy(Payment $payment): JsonResponse
    {
        $payment->delete();

        return response()->json(['message' => 'Payment deleted']);
    }
}
