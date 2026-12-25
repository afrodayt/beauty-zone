<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ClientStatus;
use App\Enums\ExpenseType;
use App\Enums\PackageStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientPackage;
use App\Models\Device;
use App\Models\PackageTemplate;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class MetaController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'clients' => Client::query()->select(['id', 'full_name', 'phone'])->orderBy('full_name')->limit(200)->get(),
            'services' => Service::query()->where('is_active', true)->orderBy('name')->get()
                ->map(static fn (Service $service): array => $service->only(['id', 'name', 'color', 'base_price', 'required_device_id'])),
            'devices' => Device::query()->select(['id', 'name'])->orderBy('name')->get(),
            // New booking selectors use only bookable accounts and qualification metadata.
            'masters' => User::query()
                ->select(['id', 'name', 'all_services', 'qualified_service_ids'])
                ->where('is_bookable', true)
                ->orderBy('name')
                ->get()
                ->map(static fn (User $user): array => [
                    'id' => $user->id, 'name' => $user->name,
                    'all_services' => $user->all_services, 'service_ids' => $user->qualifiedServiceIds(),
                ]),
            // Filters over historical visits also need disabled/legacy masters, never login identifiers.
            'calendar_masters' => User::query()->select(['id', 'name'])
                ->where(static fn ($query) => $query->where('role', UserRole::MASTER->value)
                    ->orWhere('is_bookable', true)->orWhereHas('visits'))
                ->orderBy('name')->get(),
            // Prices and all sold packages are for administrators; a master asks for the packages of one visit.
            'package_templates' => Gate::denies('manage-packages') ? [] : PackageTemplate::query()->select(['id', 'name', 'procedure_count', 'price'])->where('is_active', true)->orderBy('name')->get(),
            'active_packages' => Gate::denies('manage-packages') ? [] : ClientPackage::query()
                ->select(['id', 'client_id', 'name', 'remaining_procedures', 'expires_at'])
                ->where('status', PackageStatus::ACTIVE->value)
                ->where('remaining_procedures', '>', 0)
                ->orderByDesc('expires_at')
                ->limit(500)
                ->get(),
            'enums' => [
                'client_statuses' => ClientStatus::values(),
                'visit_statuses' => VisitStatus::values(),
                'payment_methods' => PaymentMethod::values(),
                'package_statuses' => PackageStatus::values(),
                'expense_types' => ExpenseType::values(),
            ],
        ]);
    }
}
