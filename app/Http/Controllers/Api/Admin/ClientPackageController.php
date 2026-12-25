<?php

namespace App\Http\Controllers\Api\Admin;

use App\DTO\Admin\ClientPackageData;
use App\Enums\PackageStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ClientPackageStoreRequest;
use App\Http\Requests\Admin\ClientPackageUpdateRequest;
use App\Http\Resources\Admin\ClientPackageResource;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\PackageOperation;
use App\Models\PackageTemplate;
use App\Services\Admin\CalendarService;
use App\Services\Admin\LedgerIntent;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClientPackageController extends Controller
{
    public const RELATIONS = [
        'client:id,full_name,phone,deleted_at',
        'template:id,name,service_id',
        'template.service:id,name',
        'service:id,name',
        'payment',
        'redemptions.visit:id,service_id,visit_status,deleted_at',
        'redemptions.visit.service:id,name',
        'operations',
    ];

    /** What a master may see: enough to choose the package in a visit. */
    public const REDEEM_RELATIONS = ['template:id,name,service_id', 'template.service:id,name', 'service:id,name'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $manages = Gate::allows('manage-packages');
        // A master gets only the usable packages of one client for one service, never the whole list.
        $required = $manages ? 'nullable' : 'required';
        $filters = $request->validate([
            'client_id' => [$required, 'integer', 'min:1'],
            'service_id' => [$required, 'integer', 'min:1'],
            'state' => ['nullable', Rule::in([
                ...PackageStatus::values(),
                ClientPackage::STATE_EXPIRES_SOON,
                // Tells whether a package is paid: for a master it does not exist.
                ...($manages ? [ClientPackage::STATE_USED_UNPAID] : []),
            ])],
        ]);
        $search = trim((string) $request->string('search'));

        $packages = ClientPackage::query()
            ->with($manages ? self::RELATIONS : self::REDEEM_RELATIONS)
            ->when(! $manages, static fn ($query): mixed => $query->inState(PackageStatus::ACTIVE->value))
            ->when(isset($filters['service_id']), static fn ($query): mixed => $query->forService((int) $filters['service_id']))
            ->when(
                $request->filled('client_id'),
                static fn ($query): mixed => $query->where('client_id', (int) $request->integer('client_id'))
            )
            ->when($request->filled('status'), static fn ($query): mixed => $query->where('status', $request->string('status')))
            ->when(isset($filters['state']), static fn ($query): mixed => $query->inState($filters['state']))
            ->when($search !== '', static fn ($query): mixed => $query->where(static fn ($any) => $any
                ->where('name', 'like', "%{$search}%")
                ->orWhereHas('client', static fn ($client) => $client->where(static fn ($match) => $match
                    ->where('full_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")))))
            ->latest('created_at')->orderByDesc('id')
            ->paginate(max(1, min(100, (int) $request->integer('per_page', 20))));

        return ClientPackageResource::collection($packages);
    }

    /**
     * Records only the package: no payment is created or changed, the package is unpaid until its payment is entered.
     */
    public function store(ClientPackageStoreRequest $request): ClientPackageResource
    {
        $data = ClientPackageData::fromArray($request->validated());
        $key = strtolower($request->validated('idempotency_key'));

        $package = LedgerIntent::create(ClientPackage::class, $key, [
            'client_id' => $data->clientId,
            'package_template_id' => $data->packageTemplateId,
            'service_id' => $data->serviceId,
            'purchased_on' => $data->purchasedOn,
            'name' => $data->name,
            'total_procedures' => $data->totalProcedures,
            'remaining_procedures' => $data->remainingProcedures,
            'purchased_amount' => $data->purchasedAmount,
            'expires_at' => $data->expiresAtUtc?->toDateTimeString(),
            'status' => PackageStatus::ACTIVE->value,
        ], fn (): array => $this->prepareSale($data, $key, $request->boolean('allow_duplicate')));

        return new ClientPackageResource($package->load(self::RELATIONS));
    }

    public function show(ClientPackage $clientPackage): ClientPackageResource
    {
        return new ClientPackageResource($clientPackage->load(self::RELATIONS));
    }

    public function update(ClientPackageUpdateRequest $request, ClientPackage $clientPackage): ClientPackageResource
    {
        $package = DB::transaction(function () use ($request, $clientPackage): ClientPackage {
            // VisitService locks the same row before it changes the balance.
            $current = ClientPackage::query()->lockForUpdate()->findOrFail($clientPackage->id);
            abort_unless(
                hash_equals($current->revision(), $request->validated('revision')),
                409,
                'Пакет уже изменён или по нему прошло списание. Список обновлён, проверьте данные и повторите.'
            );

            $wasCanceled = $current->status === PackageStatus::CANCELED;
            $oldTerm = $current->expires_at;
            $expiresAt = $request->validated('expires_at');
            $current->expires_at = $expiresAt === null ? null : CarbonImmutable::parse($expiresAt)->utc();
            $current->status = match (true) {
                $request->validated('status') === PackageStatus::CANCELED->value => PackageStatus::CANCELED,
                $current->remaining_procedures <= 0 => PackageStatus::EXHAUSTED,
                // Closed by hand, whatever its date says: only a new term opens it again.
                $current->status === PackageStatus::EXPIRED && ! $current->isDirty('expires_at') => PackageStatus::EXPIRED,
                default => PackageStatus::ACTIVE,
            };
            $termChanged = $current->isDirty('expires_at');
            $current->save();

            if ($termChanged) {
                PackageOperation::record($current, PackageOperation::TERM_CHANGED, $this->term($oldTerm).' → '.$this->term($current->expires_at));
            }
            if ($wasCanceled !== ($current->status === PackageStatus::CANCELED)) {
                PackageOperation::record($current, $wasCanceled ? PackageOperation::REOPENED : PackageOperation::CANCELED);
            }

            return $current;
        }, 3);

        return new ClientPackageResource($package->load(self::RELATIONS));
    }

    public function destroy(): JsonResponse
    {
        return response()->json(['message' => 'Удаление пакетов запрещено. Отмените пакет, чтобы сохранить историю.'], 409);
    }

    private function term(?DateTimeInterface $at): string
    {
        return $at === null ? 'без срока' : 'до '.CarbonImmutable::instance($at)->setTimezone(CalendarService::TIMEZONE)->format('d.m.Y H:i');
    }

    /**
     * Runs inside the assignment's transaction. The client lock makes two assignments run one after another.
     *
     * @return array<string, mixed> what the package takes from its template, copied so that later edits do not reach it
     */
    private function prepareSale(ClientPackageData $data, string $key, bool $allowDuplicate): array
    {
        $snapshot = [];
        $client = Client::withTrashed()->lockForUpdate()->find($data->clientId);
        if ($client === null || $client->trashed()) {
            throw ValidationException::withMessages(['client_id' => ['Клиент архивирован или не найден.']]);
        }

        if ($data->packageTemplateId !== null) {
            $template = PackageTemplate::query()->sharedLock()->find($data->packageTemplateId);
            if ($template === null || ! $template->is_active) {
                throw ValidationException::withMessages(['package_template_id' => ['Шаблон отключён. Выберите действующий.']]);
            }
            if ($template->service_id === null) {
                throw ValidationException::withMessages(['package_template_id' => ['В старом шаблоне нет услуги. Создайте новый шаблон на одну услугу.']]);
            }

            // Valid through the end of the salon day that is duration_days after the day of purchase.
            $expiresAt = CarbonImmutable::parse($data->purchasedOn, CalendarService::TIMEZONE)
                ->addDays($template->duration_days)->endOfDay()->startOfSecond()->utc();
            if ($expiresAt->isPast()) {
                throw ValidationException::withMessages(['purchased_on' => ["Срок по шаблону ({$template->duration_days} дн.) от этой даты уже истёк."]]);
            }
            $snapshot = [
                'service_id' => $template->service_id,
                'validity_days' => $template->duration_days,
                'expires_at' => $expiresAt,
            ];
        }

        if ($allowDuplicate) {
            return $snapshot;
        }

        // The same key is not a duplicate: the insert then fails as unique and LedgerIntent returns the saved package.
        $same = ClientPackage::query()
            ->where('client_id', $data->clientId)
            ->inState(PackageStatus::ACTIVE->value)
            ->where(static fn ($query) => $query->whereNull('idempotency_key')->orWhere('idempotency_key', '!=', $key))
            ->when(
                $data->packageTemplateId !== null,
                static fn ($query) => $query->where('package_template_id', $data->packageTemplateId),
                static fn ($query) => $query->whereNull('package_template_id')->where('name', $data->name)
            )
            ->lockForUpdate()->first();

        if ($same !== null) {
            throw ValidationException::withMessages(['allow_duplicate' => [sprintf(
                'У клиента уже есть действующий пакет «%s»: осталось %d из %d.',
                $same->name,
                $same->remaining_procedures,
                $same->total_procedures
            )]]);
        }

        return $snapshot;
    }
}
