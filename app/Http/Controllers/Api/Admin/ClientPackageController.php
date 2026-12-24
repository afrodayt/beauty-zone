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
use App\Models\PackageTemplate;
use App\Services\Admin\LedgerIntent;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClientPackageController extends Controller
{
    /** The history is part of every answer: a package has at most as many deductions as procedures. */
    public const RELATIONS = [
        'client:id,full_name,phone,deleted_at',
        'template:id,name,service_id',
        'template.service:id,name',
        'redemptions.visit:id,service_id,visit_status,deleted_at',
        'redemptions.visit.service:id,name',
    ];

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'state' => ['nullable', Rule::in([...PackageStatus::values(), ClientPackage::STATE_EXPIRES_SOON])],
        ]);
        $search = trim((string) $request->string('search'));

        $packages = ClientPackage::query()
            ->with(self::RELATIONS)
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
     * Records only the package: no payment is created or changed.
     */
    public function store(ClientPackageStoreRequest $request): ClientPackageResource
    {
        $data = ClientPackageData::fromArray($request->validated());
        $key = strtolower($request->validated('idempotency_key'));

        $package = LedgerIntent::create(ClientPackage::class, $key, [
            'client_id' => $data->clientId,
            'package_template_id' => $data->packageTemplateId,
            'name' => $data->name,
            'total_procedures' => $data->totalProcedures,
            'remaining_procedures' => $data->remainingProcedures,
            'purchased_amount' => $data->purchasedAmount,
            'expires_at' => $data->expiresAtUtc?->toDateTimeString(),
            'status' => PackageStatus::ACTIVE->value,
        ], fn () => $this->ensureAssignable($data, $key, $request->boolean('allow_duplicate')));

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

            $expiresAt = $request->validated('expires_at');
            $current->expires_at = $expiresAt === null ? null : CarbonImmutable::parse($expiresAt)->utc();
            $current->status = match (true) {
                $request->validated('status') === PackageStatus::CANCELED->value => PackageStatus::CANCELED,
                $current->remaining_procedures <= 0 => PackageStatus::EXHAUSTED,
                // Closed by hand, whatever its date says: only a new term opens it again.
                $current->status === PackageStatus::EXPIRED && ! $current->isDirty('expires_at') => PackageStatus::EXPIRED,
                default => PackageStatus::ACTIVE,
            };
            $current->save();

            return $current;
        }, 3);

        return new ClientPackageResource($package->load(self::RELATIONS));
    }

    public function destroy(): JsonResponse
    {
        return response()->json(['message' => 'Удаление пакетов запрещено. Отмените пакет, чтобы сохранить историю.'], 409);
    }

    /**
     * Runs inside the assignment's transaction. The client lock makes two assignments run one after another.
     */
    private function ensureAssignable(ClientPackageData $data, string $key, bool $allowDuplicate): void
    {
        $client = Client::withTrashed()->lockForUpdate()->find($data->clientId);
        if ($client === null || $client->trashed()) {
            throw ValidationException::withMessages(['client_id' => ['Клиент архивирован или не найден.']]);
        }

        if ($data->packageTemplateId !== null) {
            $template = PackageTemplate::query()->sharedLock()->find($data->packageTemplateId);
            if ($template === null || ! $template->is_active) {
                throw ValidationException::withMessages(['package_template_id' => ['Шаблон отключён. Выберите действующий.']]);
            }
        }

        if ($allowDuplicate) {
            return;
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
    }
}
