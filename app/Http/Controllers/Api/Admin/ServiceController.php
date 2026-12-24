<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ServiceRequiredDeviceRequest;
use App\Http\Requests\Admin\ServiceStoreRequest;
use App\Http\Requests\Admin\ServiceUpdateRequest;
use App\Http\Resources\Admin\ServiceResource;
use App\Models\Service;
use App\Services\Admin\RequiredDeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ServiceController extends Controller
{
    public function __construct(private readonly RequiredDeviceService $requiredDevices) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $services = Service::query()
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

    public function update(ServiceUpdateRequest $request, Service $service): ServiceResource
    {
        $service->fill([
            ...$request->validated(),
            'is_active' => $request->boolean('is_active', $service->is_active),
            'color' => $request->validated('color') ?? $service->color,
        ]);
        $service->save();
        $service->refresh();

        return new ServiceResource($service);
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

    public function destroy(Request $request, Service $service): JsonResponse
    {
        abort_unless($request->user()?->role === UserRole::ADMIN, 403);
        $service->delete();

        return response()->json(['message' => 'Service deleted']);
    }
}
