<?php

namespace App\Http\Controllers\Api\Admin;

use App\DTO\Admin\VisitData;
use App\Enums\InquiryStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\InquiryVisitRequest;
use App\Http\Resources\Admin\SiteInquiryResource;
use App\Http\Resources\Admin\VisitResource;
use App\Models\SiteInquiry;
use App\Services\Admin\InquiryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Requests from the public order form, newest first, and their handling. Admins only (route gate).
 * Reading an inquiry or its draft changes nothing; only a saved visit makes it BOOKED.
 */
class SiteInquiryController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(private readonly InquiryService $inquiries) {}

    public function index(Request $request): JsonResponse
    {
        $status = $request->validate(['status' => ['nullable', Rule::enum(InquiryStatus::class)]])['status'] ?? null;

        $inquiries = SiteInquiry::query()
            ->select([
                'id',
                'name',
                'phone',
                'service_name',
                'price_label',
                'price_cents',
                // Until its migration has run the list works without it.
                ...(Schema::hasColumn('site_inquiries', 'regular_price_cents') ? ['regular_price_cents'] : []),
                'preferred_date',
                'comment',
                'status',
                'visit_id',
                'created_at',
            ])
            ->with('visit:id,visit_status,starts_at,deleted_at')
            ->when($status !== null, static fn ($query) => $query->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        // All inquiries by status, whatever the filter; a status without inquiries is left out.
        $counts = SiteInquiry::query()->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(static fn ($total): int => (int) $total);

        return $this->privateJson(SiteInquiryResource::collection($inquiries)->additional([
            'meta' => ['status_counts' => (object) $counts->all()],
        ]));
    }

    /**
     * One inquiry with a draft for the visit form.
     */
    public function show(SiteInquiry $siteInquiry): JsonResponse
    {
        return $this->privateJson((new SiteInquiryResource($siteInquiry->load('visit')))->additional([
            'draft' => $this->inquiries->draft($siteInquiry),
        ]));
    }

    public function updateStatus(Request $request, SiteInquiry $siteInquiry): JsonResponse
    {
        $data = $request->validate(
            [
                'status' => ['required', 'string', Rule::in(InquiryStatus::manual())],
                'expected_status' => ['required', 'string', Rule::enum(InquiryStatus::class)],
            ],
            [
                'status.*' => 'Недопустимый статус заявки.',
                'expected_status.*' => 'Не указан текущий статус заявки. Обновите страницу и повторите.',
            ]
        );

        $inquiry = $this->inquiries->changeStatus(
            $siteInquiry,
            InquiryStatus::from($data['expected_status']),
            InquiryStatus::from($data['status'])
        );

        return $this->privateJson(new SiteInquiryResource($inquiry->load('visit')));
    }

    public function storeVisit(InquiryVisitRequest $request, SiteInquiry $siteInquiry): JsonResponse
    {
        $visit = $this->inquiries->book($siteInquiry, VisitData::fromArray($request->validated()));

        return $this->privateJson(new VisitResource($visit));
    }

    /**
     * Personal data: never kept by the browser or any proxy.
     */
    private function privateJson(JsonResource $resource): JsonResponse
    {
        return $resource->response()
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }
}
