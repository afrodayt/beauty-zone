<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\SiteInquiryResource;
use App\Models\SiteInquiry;
use Illuminate\Http\JsonResponse;

/**
 * Read-only list of requests from the public order form, newest first. Admins only (route gate).
 */
class SiteInquiryController extends Controller
{
    private const PER_PAGE = 20;

    public function index(): JsonResponse
    {
        $inquiries = SiteInquiry::query()
            ->select([
                'id',
                'name',
                'phone',
                'service_name',
                'price_label',
                'price_cents',
                'preferred_date',
                'comment',
                'created_at',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        // Personal data: never kept by the browser or any proxy.
        return SiteInquiryResource::collection($inquiries)
            ->response()
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }
}
