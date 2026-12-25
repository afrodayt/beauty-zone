<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\PackageStatus;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PaymentStoreRequest;
use App\Http\Requests\Admin\PaymentUpdateRequest;
use App\Http\Resources\Admin\PaymentResource;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\PackageRedemption;
use App\Models\Payment;
use App\Models\Visit;
use App\Services\Admin\FinancePeriod;
use App\Services\Admin\LedgerIntent;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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

        $payments = Payment::query()->visibleToUser()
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
        $packageId = $request->validated('client_package_id');
        if ($packageId !== null) {
            Gate::authorize('manage-packages');
            $data['client_package_id'] = (int) $packageId;
        }
        if ($data['payment_method'] === PaymentMethod::PACKAGE->value) {
            // Redeeming a package brings no money: its payment was received when the package was paid.
            throw ValidationException::withMessages(['payment_method' => ['«Пакет» — не поступление денег. Выберите, как клиент заплатил.']]);
        }
        $key = strtolower($request->validated('idempotency_key'));
        $payment = LedgerIntent::create(Payment::class, $key, $data, function () use ($data, $key): void {
            $this->lockLink($data['client_id'], $data['visit_id'], false);
            if (isset($data['client_package_id'])) {
                $this->ensurePackageUnpaid($data, $key);
            }
        });

        return new PaymentResource($payment->load('client:id,full_name,phone'));
    }

    public function show(Payment $payment): PaymentResource
    {
        $this->authorizePackagePayment($payment);

        return new PaymentResource($payment->load('client:id,full_name,phone'));
    }

    public function update(PaymentUpdateRequest $request, Payment $payment): PaymentResource
    {
        $this->authorizePackagePayment($payment);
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
            if ($fresh->client_package_id !== null && $data['amount'] !== $fresh->amount) {
                throw ValidationException::withMessages(['amount' => ['Сумма оплаты пакета равна сумме пакета и не меняется.']]);
            }
            if ($data['payment_method'] === PaymentMethod::PACKAGE->value && $fresh->payment_method !== PaymentMethod::PACKAGE) {
                throw ValidationException::withMessages(['payment_method' => ['«Пакет» — не поступление денег. Выберите, как клиент заплатил.']]);
            }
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
            if (! $historical && PackageRedemption::query()->where('visit_id', $visitId)->where('covers_charge', true)->lockForUpdate()->first(['id']) !== null) {
                throw ValidationException::withMessages(['visit_id' => ['Визит уже оплачен пакетом. Второй платёж за него не нужен.']]);
            }
        }
    }

    private function authorizePackagePayment(Payment $payment): void
    {
        if ($payment->client_package_id !== null) {
            Gate::authorize('manage-packages');
        }
    }

    /**
     * One payment for the whole price of a package, under the package lock. Caller holds the client lock.
     *
     * @param  array<string, mixed>  $data
     */
    private function ensurePackageUnpaid(array $data, string $key): void
    {
        $package = ClientPackage::query()->lockForUpdate()->findOrFail($data['client_package_id']);
        $error = match (true) {
            $package->client_id !== $data['client_id'] => 'Пакет не принадлежит этому клиенту.',
            $data['visit_id'] !== null => 'Оплата пакета не привязывается к визиту.',
            $package->purchased_on === null => 'Пакет продан до учёта оплат по пакетам. Проверьте его оплату в журнале платежей.',
            $package->status === PackageStatus::CANCELED => 'Пакет отменён. Чтобы принять оплату, сначала снимите отмену.',
            // The same key is a retry: the insert fails as unique and LedgerIntent returns the saved payment.
            Payment::query()->where('client_package_id', $package->id)->lockForUpdate()
                ->get(['idempotency_key'])->contains(static fn (Payment $paid): bool => $paid->idempotency_key !== $key) => 'Пакет уже оплачен. Второй платёж не записан.',
            $package->purchased_amount !== $data['amount'] => "Сумма оплаты должна быть равна сумме пакета: {$package->purchased_amount} EUR.",
            default => null,
        };

        if ($error !== null) {
            throw ValidationException::withMessages(['client_package_id' => [$error]]);
        }
    }

    public function destroy(Payment $payment): JsonResponse
    {
        $this->authorizePackagePayment($payment);
        $payment->delete();

        return response()->json(['message' => 'Payment deleted']);
    }
}
