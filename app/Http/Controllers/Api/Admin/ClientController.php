<?php

namespace App\Http\Controllers\Api\Admin;

use App\DTO\Admin\ClientData;
use App\Enums\ClientAcquisitionSource;
use App\Enums\ClientCohort;
use App\Enums\ClientStatus;
use App\Enums\InquiryStatus;
use App\Enums\PackageStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ClientStoreRequest;
use App\Http\Requests\Admin\ClientUpdateRequest;
use App\Http\Resources\Admin\ClientPackageResource;
use App\Http\Resources\Admin\ClientResource;
use App\Http\Resources\Admin\PaymentResource;
use App\Http\Resources\Admin\VisitResource;
use App\Models\Client;
use App\Models\Service;
use App\Models\SiteInquiry;
use App\Models\Visit;
use App\Services\Admin\ClientPhone;
use App\Services\Admin\FinanceService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ClientController extends Controller
{
    private const HISTORY_PAGE_SIZE = 30;

    public function __construct(private readonly FinanceService $financeService, private readonly ClientPhone $phones) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $search = trim((string) $request->string('search', ''));
        $status = $request->string('status')->toString();
        $archive = $request->boolean('archive');
        if ($archive) {
            Gate::authorize('manage-client-archive');
        }

        // A MASTER cannot even filter by business classifications.
        if ($request->hasAny(['cohort', 'acquisition_source'])) {
            Gate::authorize('manage-client-acquisition');
        }
        $filters = $request->validate([
            'cohort' => ['sometimes', 'nullable', Rule::in([...ClientCohort::values(), 'unknown'])],
            'acquisition_source' => ['sometimes', 'nullable', Rule::in([...ClientAcquisitionSource::values(), 'unknown'])],
        ]);

        $clients = Client::query()
            ->when(isset($filters['cohort']), static fn ($query) => $filters['cohort'] === 'unknown'
                ? $query->whereNull('cohort') : $query->where('cohort', $filters['cohort']))
            ->when(isset($filters['acquisition_source']), static fn ($query) => $filters['acquisition_source'] === 'unknown'
                ? $query->whereNull('acquisition_source') : $query->where('acquisition_source', $filters['acquisition_source']))
            ->when($archive, static fn ($query) => $query->onlyTrashed())
            ->withMax(['visits as actual_last_visit_at' => self::arrivedVisits(...)], 'starts_at')
            ->withMin(['visits as actual_first_visit_at' => self::arrivedVisits(...)], 'starts_at')
            ->withCount(['visits as arrived_visits_count' => self::arrivedVisits(...)])
            ->when($search !== '', static function ($query) use ($search): void {
                $query->where(function ($subQuery) use ($search): void {
                    $subQuery->where('full_name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->when($status !== '', static fn ($query): mixed => $query->where('status', $status))
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate(max(1, min(100, (int) $request->integer('per_page', 20))));

        $clients->getCollection()->transform(function (Client $client): Client {
            $client->setAttribute('balance_eur', $this->financeService->clientBalance($client->id));

            return $client;
        });

        return ClientResource::collection($clients);
    }

    public function phoneMatches(Request $request): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:50'], 'exclude_id' => ['nullable', 'integer']]);

        return response()->json($this->phones->matches($data['phone'], isset($data['exclude_id']) ? (int) $data['exclude_id'] : null));
    }

    public function store(ClientStoreRequest $request): ClientResource
    {
        $data = ClientData::fromArray([
            ...$request->validated(),
            'status' => $request->input('status', ClientStatus::NEW->value),
        ]);

        $client = Client::query()->create([...$this->mapClientData($data), ...$request->safe()->only(['cohort', 'acquisition_source'])]);
        $client->setAttribute('balance_eur', 0);

        return (new ClientResource($client))->additional(['meta' => [
            'phone_matches' => $this->phones->matches($client->phone, $client->id),
        ]]);
    }

    public function show(Request $request, Client $client): JsonResponse
    {
        // Archived cards include medical/contact notes; historical visit references do not grant full access.
        abort_if($client->trashed() && Gate::denies('manage-client-archive'), 404);
        $this->addSummary($client);

        $visits = $client->visits()
            ->with(['service', 'device', 'master', 'clientPackage', 'packageRedemption'])
            ->latest('starts_at')->orderByDesc('id')
            ->paginate(self::HISTORY_PAGE_SIZE, ['*'], 'visits_page', max(1, $request->integer('visits_page', 1)));

        $payments = $client->payments()->visibleToUser()
            ->with('visit:id,starts_at')
            ->latest('paid_at')->orderByDesc('id')
            ->paginate(self::HISTORY_PAGE_SIZE, ['*'], 'payments_page', max(1, $request->integer('payments_page', 1)));

        $packages = $client->clientPackages()
            ->when(
                Gate::allows('manage-packages'),
                static fn ($query) => $query->with(ClientPackageController::RELATIONS),
                static fn ($query) => $query->with(ClientPackageController::REDEEM_RELATIONS)->inState(PackageStatus::ACTIVE->value)
            )
            ->latest('created_at')->orderByDesc('id')->get();

        $linked = [];
        if (Gate::allows('manage-client-acquisition')) {
            // No phone/name matching or automatic source attribution. The link follows the current visit client.
            $inquiries = SiteInquiry::query()->where('status', InquiryStatus::BOOKED->value)
                ->whereHas('visit', static fn ($query) => $query->where('client_id', $client->id))
                ->with('visit:id,client_id,starts_at,visit_status,deleted_at')
                ->latest('created_at')->orderByDesc('id')
                ->paginate(self::HISTORY_PAGE_SIZE, ['id', 'visit_id', 'created_at'], 'inquiries_page', max(1, $request->integer('inquiries_page', 1)));
            $linked = [
                'linked_inquiries' => $inquiries->getCollection()->map(static fn (SiteInquiry $inquiry) => [
                    'id' => $inquiry->id,
                    'created_at' => $inquiry->created_at?->toIso8601String(),
                    'visit_id' => $inquiry->visit_id,
                    'visit_starts_at' => $inquiry->visit?->starts_at?->toIso8601String(),
                    'visit_status' => $inquiry->visit?->visit_status?->value,
                    'visit_deleted' => $inquiry->visit?->trashed() ?? true,
                ])->values(),
                'inquiries_meta' => $this->pageMeta($inquiries),
            ];
        }

        // Keep the existing arrays intact for the modal and other readers; metadata is separate.
        return response()->json([
            'client' => new ClientResource($client),
            'visits' => VisitResource::collection($visits->getCollection()),
            'payments' => PaymentResource::collection($payments->getCollection()),
            'packages' => ClientPackageResource::collection($packages),
            ...$linked,
            'history_meta' => [
                'visits' => $this->pageMeta($visits),
                'payments' => $this->pageMeta($payments),
            ],
        ]);
    }

    public function update(ClientUpdateRequest $request, Client $client): ClientResource|JsonResponse
    {
        $result = DB::transaction(function () use ($request, $client): Client|JsonResponse {
            $current = Client::query()->lockForUpdate()->findOrFail($client->id);

            if (! hash_equals($current->profileRevision(), $request->validated('revision'))) {
                return (new ClientResource($this->addSummary($current)))->additional([
                    'message' => 'Карточка уже изменена. Загрузите актуальные данные перед сохранением.',
                ])->response()->setStatusCode(409);
            }

            $data = ClientData::fromArray([
                ...$request->validated(),
                'status' => $request->input('status', $current->status->value),
            ]);
            $current->fill([...$this->mapClientData($data), ...$request->safe()->only(['cohort', 'acquisition_source'])])->save();

            return $this->addSummary($current->refresh());
        }, 3);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        // Read after commit, not from either updater's earlier transaction snapshot.
        // If two owners save the same new number, at least the last committer sees the other.
        return (new ClientResource($result))->additional(['meta' => [
            'phone_matches' => $this->phones->matches($result->phone, $result->id),
        ]]);
    }

    public function destroy(Client $client): JsonResponse
    {
        Gate::authorize('manage-client-archive');

        return DB::transaction(function () use ($client): JsonResponse {
            // VisitService locks the same client before changing any visit for this client.
            $current = Client::query()->lockForUpdate()->findOrFail($client->id);
            $now = now('UTC')->toImmutable();
            $liveVisit = Visit::query()
                ->where('client_id', $current->id)
                ->whereIn('visit_status', VisitStatus::occupying())
                ->where('starts_at', '>', $now->subMinutes(Service::MAX_DURATION_MINUTES))
                ->orderBy('starts_at')->lockForUpdate()->get()
                ->first(static fn (Visit $visit): bool => $visit->endsAt()->gt($now));

            abort_if($liveVisit !== null, 409, 'У клиента есть предстоящий или текущий визит. Сначала отмените или перенесите запись, затем архивируйте клиента.');

            $current->delete();

            return response()->json(['message' => 'Клиент архивирован. История сохранена.']);
        }, 3);
    }

    public function restore(Client $client): ClientResource
    {
        Gate::authorize('manage-client-archive');

        return DB::transaction(function () use ($client): ClientResource {
            $current = Client::withTrashed()->lockForUpdate()->findOrFail($client->id);
            if ($current->trashed()) {
                $current->restore();
            }

            return new ClientResource($this->addSummary($current->refresh()));
        }, 3);
    }

    private static function arrivedVisits($query): void
    {
        $query->where('visit_status', VisitStatus::ARRIVED->value);
    }

    /** Old persisted summaries may already be wrong; read the actual maximum without rewriting history. */
    private function addSummary(Client $client): Client
    {
        $client->loadMax(['visits as actual_last_visit_at' => self::arrivedVisits(...)], 'starts_at');
        $client->loadMin(['visits as actual_first_visit_at' => self::arrivedVisits(...)], 'starts_at');
        $client->loadCount(['visits as arrived_visits_count' => self::arrivedVisits(...)]);
        $client->setAttribute('balance_eur', $this->financeService->clientBalance($client->id));

        return $client;
    }

    /** @return array{total: int, per_page: int, current_page: int, last_page: int} */
    private function pageMeta(LengthAwarePaginator $paginator): array
    {
        return ['total' => $paginator->total(), 'per_page' => $paginator->perPage(), 'current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage()];
    }

    /** @return array<string, mixed> */
    private function mapClientData(ClientData $data): array
    {
        return [
            'full_name' => $data->fullName,
            'phone' => $data->phone,
            'birth_date' => $data->birthDate,
            'status' => $data->status,
            'notes' => $data->notes,
            'contra_pregnancy' => $data->contraPregnancy,
            'contra_allergy' => $data->contraAllergy,
            'contra_skin_damage' => $data->contraSkinDamage,
            'contra_varicose' => $data->contraVaricose,
        ];
    }
}
