<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ServiceRequiredDeviceRequest;
use App\Http\Requests\Admin\ServiceStoreRequest;
use App\Http\Requests\Admin\ServiceUpdateRequest;
use App\Http\Resources\Admin\ServiceResource;
use App\Models\Device;
use App\Models\Service;
use App\Services\Admin\RequiredDeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class ServiceController extends Controller
{
    public function __construct(private readonly RequiredDeviceService $requiredDevices) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        // Legacy soft-deleted codes stay reserved; only the admin catalog explicitly requests them.
        $includeRetired = $request->boolean('include_retired') && $request->user()?->role === UserRole::ADMIN;
        $services = Service::query()
            ->when($includeRetired, static fn ($query): mixed => $query->withTrashed())
            ->when($request->has('active'), static fn ($query): mixed => $query->where('is_active', $request->boolean('active')))
            ->orderBy('name')
            ->paginate((int) $request->integer('per_page', 50));

        return ServiceResource::collection($services)->additional([
            'meta' => [
                'public_services' => array_map(static fn (array $service): array => [
                    'id' => $service['id'],
                    'name' => $service['name'],
                ], config('site_catalog.services', [])),
                'max_duration_minutes' => Service::MAX_DURATION_MINUTES,
            ],
        ]);
    }

    public function store(ServiceStoreRequest $request): ServiceResource
    {
        $service = $this->requiredDevices->createService([
            ...$request->validated(),
            'is_active' => $request->boolean('is_active', true),
            'color' => $request->validated('color') ?? '#0d6efd',
        ]);

        return new ServiceResource($service);
    }

    public function show(Service $service): ServiceResource
    {
        return new ServiceResource($service);
    }

    public function update(ServiceUpdateRequest $request, Service $service): ServiceResource|JsonResponse
    {
        // Re-read and compare under the same row lock as apparatus assignment and visit booking.
        return DB::transaction(function () use ($request, $service): ServiceResource|JsonResponse {
            $current = Service::query()->lockForUpdate()->findOrFail($service->id);

            if (! hash_equals($current->operationalRevision(), $request->validated('revision'))) {
                return (new ServiceResource($current))->additional([
                    'message' => 'Услуга уже изменена другим пользователем. Загрузите актуальную версию и проверьте свои правки.',
                ])->response()->setStatusCode(409);
            }

            $attributes = $request->safe()->except(['revision']);
            $current->fill([
                ...$attributes,
                'is_active' => $request->boolean('is_active', $current->is_active),
                'color' => $request->validated('color') ?? $current->color,
            ])->save();

            return new ServiceResource($current->refresh());
        }, 3);
    }

    public function updateRequiredDevice(ServiceRequiredDeviceRequest $request, Service $service): ServiceResource
    {
        $deviceId = $request->validated('required_device_id');
        $result = $this->requiredDevices->assign($service, $deviceId === null ? null : (int) $deviceId);

        return (new ServiceResource($result['service']))->additional([
            'meta' => [
                'allocated_visits' => $result['allocated_visits'],
                'conflicting_visits' => $result['conflicting_visits'],
            ],
        ]);
    }

    public function restore(Request $request, Service $service): ServiceResource
    {
        abort_unless($request->user()?->role === UserRole::ADMIN, 403);

        return DB::transaction(function () use ($service): ServiceResource {
            $current = Service::withTrashed()->lockForUpdate()->findOrFail($service->id);
            $clearedUnavailableDevice = false;

            if ($current->trashed()) {
                // A deleted apparatus cannot safely remain the required resource of a restored service.
                // Keep all historical visits untouched; the administrator can explicitly assign a new apparatus.
                if ($current->required_device_id !== null
                    && Device::query()->lockForUpdate()->find($current->required_device_id) === null) {
                    $current->required_device_id = null;
                    $clearedUnavailableDevice = true;
                }
                $current->is_active = false;
                $current->restore();
            }

            return (new ServiceResource($current->refresh()))->additional([
                'meta' => ['cleared_unavailable_device' => $clearedUnavailableDevice],
            ]);
        }, 3);
    }

    public function destroy(Request $request, Service $service): JsonResponse
    {
        abort_unless($request->user()?->role === UserRole::ADMIN, 403);

        return response()->json(['message' => 'Удаление услуг запрещено. Отключите услугу, чтобы сохранить историю.'], 409);
    }
}
