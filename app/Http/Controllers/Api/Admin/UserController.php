<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\MasterBookingUpdateRequest;
use App\Http\Requests\Admin\MasterScheduleUpdateRequest;
use App\Http\Requests\Admin\UserStoreRequest;
use App\Http\Resources\Admin\UserResource;
use App\Models\User;
use App\Services\Admin\MasterBookingService;
use App\Services\Admin\MasterScheduleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('manage-user-accounts');

        $search = trim((string) $request->string('search', ''));
        $role = $request->string('role')->toString();

        $users = User::query()
            ->select(['id', 'name', 'email', 'role', 'is_bookable', 'all_services', 'qualified_service_ids', 'booking_version', 'weekly_schedule', 'schedule_exceptions', 'schedule_version', 'created_at', 'updated_at'])
            ->when($search !== '', static function ($query) use ($search): void {
                $query->where(function ($subQuery) use ($search): void {
                    $subQuery
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->when($role !== '', static fn ($query): mixed => $query->where('role', $role))
            ->when($request->has('bookable') && $request->input('bookable') !== '', static fn ($query): mixed => $query->where('is_bookable', $request->boolean('bookable')))
            ->orderBy('name')
            ->paginate(max(1, min(100, (int) $request->integer('per_page', 20))));

        return UserResource::collection($users);
    }

    public function store(UserStoreRequest $request): UserResource
    {
        $data = $request->validated();
        // Hashed here because the model cast stores a value that already looks like a hash as it is.
        $data['password'] = Hash::make($data['password']);

        $user = User::query()->create($data);

        return new UserResource($user);
    }

    public function updateSchedule(MasterScheduleUpdateRequest $request, User $user, MasterScheduleService $schedules): UserResource|JsonResponse
    {
        $result = $schedules->update(
            $user,
            $request->validated('weekly_schedule'),
            $request->validated('exceptions'),
            (int) $request->validated('schedule_version'),
        );

        $resource = new UserResource($result['user']);

        return $result['conflict']
            ? $resource->additional(['message' => 'График уже изменён. Загрузите актуальную версию.'])->response()->setStatusCode(409)
            : $resource;
    }

    public function updateBooking(MasterBookingUpdateRequest $request, User $user, MasterBookingService $booking): UserResource|JsonResponse
    {
        $result = $booking->update(
            $user,
            $request->boolean('is_bookable'),
            $request->boolean('all_services'),
            array_map('intval', $request->validated('service_ids')),
            (int) $request->validated('booking_version'),
        );

        $resource = new UserResource($result['user']);

        return $result['conflict']
            ? $resource->additional(['message' => 'Настройки мастера уже изменены. Загрузите актуальную версию.'])->response()->setStatusCode(409)
            : $resource;
    }
}
