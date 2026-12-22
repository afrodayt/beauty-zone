<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ShopReservationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ShopReservationActionRequest;
use App\Http\Resources\Admin\ShopReservationResource;
use App\Models\ShopReservation;
use App\Services\Shop\ReservationWorkflow;
use App\Services\Shop\ShopRefusedException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pickup reservations ("Резервы"). Admins only (route gate). The client is never contacted from here.
 *
 * A refused action answers 409 with the reservation's current state and changes nothing.
 */
class ShopReservationController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(private readonly ReservationWorkflow $workflow) {}

    public function index(Request $request): JsonResponse
    {
        // An unknown filter shows everything.
        $filter = $request->query('status');
        $status = is_string($filter) ? ShopReservationStatus::tryFrom($filter) : null;

        $reservations = ShopReservation::query()
            ->with('product')
            ->when($status !== null, static fn ($query) => $query->where('status', $status->value))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return $this->noStore(ShopReservationResource::collection($reservations)->response());
    }

    public function confirm(ShopReservationActionRequest $request, string $reservation): JsonResponse
    {
        return $this->run((int) $reservation, fn (int $id): ShopReservation => $this->workflow->confirm(
            $id,
            $request->integer('seen_price_cents'),
            $request->validated('pickup_until'),
        ));
    }

    public function cancel(ShopReservationActionRequest $request, string $reservation): JsonResponse
    {
        return $this->run((int) $reservation, fn (int $id): ShopReservation => $this->workflow->cancel(
            $id,
            ShopReservationStatus::from($request->validated('seen_status')),
        ));
    }

    public function handOver(string $reservation): JsonResponse
    {
        return $this->run((int) $reservation, fn (int $id): ShopReservation => $this->workflow->handOver($id));
    }

    public function pickup(ShopReservationActionRequest $request, string $reservation): JsonResponse
    {
        return $this->run((int) $reservation, fn (int $id): ShopReservation => $this->workflow->setPickupUntil(
            $id,
            $request->validated('pickup_until'),
            $request->integer('lock_version'),
        ));
    }

    /**
     * @param  callable(int): ShopReservation  $action
     */
    private function run(int $id, callable $action): JsonResponse
    {
        try {
            $reservation = $action($id);
        } catch (ShopRefusedException $exception) {
            return $this->noStore(response()->json([
                'code' => $exception->reason,
                'message' => $exception->getMessage(),
                'item' => (new ShopReservationResource(ShopReservation::query()->with('product')->findOrFail($id)))->resolve(),
            ], 409));
        }

        return $this->noStore((new ShopReservationResource($reservation->load('product')))->response());
    }

    /**
     * Personal data: never kept by the browser or any proxy.
     */
    private function noStore(JsonResponse $response): JsonResponse
    {
        return $response->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }
}
