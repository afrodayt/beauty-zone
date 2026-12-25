<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PackageTemplateStoreRequest;
use App\Http\Requests\Admin\PackageTemplateUpdateRequest;
use App\Http\Resources\Admin\PackageTemplateResource;
use App\Models\ClientPackage;
use App\Models\PackageTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PackageTemplateController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $templates = PackageTemplate::query()
            ->with('service:id,name,color')
            ->withCount(['clientPackages' => static fn ($query) => $query->withTrashed()])
            ->when($request->has('active'), static fn ($query): mixed => $query->where('is_active', $request->boolean('active')))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(max(1, min(100, (int) $request->integer('per_page', 20))));

        return PackageTemplateResource::collection($templates);
    }

    public function store(PackageTemplateStoreRequest $request): PackageTemplateResource
    {
        $template = new PackageTemplate([
            ...$request->validated(),
            'is_active' => $request->boolean('is_active', true),
        ]);
        $this->ensureOneService($template);
        $template->save();

        return new PackageTemplateResource($template->load('service:id,name,color'));
    }

    public function show(PackageTemplate $packageTemplate): PackageTemplateResource
    {
        return new PackageTemplateResource($packageTemplate->load('service:id,name,color'));
    }

    /**
     * Sold packages hold their own name, service, procedures, amount and term. Older ones read the service through
     * the template, so it is fixed once the template has been sold.
     */
    public function update(PackageTemplateUpdateRequest $request, PackageTemplate $packageTemplate): PackageTemplateResource
    {
        $template = DB::transaction(function () use ($request, $packageTemplate): PackageTemplate {
            // An assignment holds a shared lock on the template, so the sale check below cannot miss it.
            $current = PackageTemplate::query()->lockForUpdate()->findOrFail($packageTemplate->id);
            abort_unless(
                hash_equals($current->revision(), $request->validated('revision')),
                409,
                'Шаблон уже изменён другим пользователем. Список обновлён, проверьте данные и повторите.'
            );

            $current->fill([
                ...$request->safe()->except(['revision']),
                'is_active' => $request->boolean('is_active', $current->is_active),
            ]);

            if ($current->isDirty('service_id')
                && ClientPackage::withTrashed()->where('package_template_id', $current->id)->exists()) {
                throw ValidationException::withMessages([
                    'service_id' => ['Шаблон уже назначен клиентам, его услугу менять нельзя. Отключите его и создайте новый.'],
                ]);
            }

            $this->ensureOneService($current);
            $current->save();

            return $current;
        }, 3);

        return new PackageTemplateResource($template->load('service:id,name,color'));
    }

    /** An old template without a service can still be switched off, but not sold. */
    private function ensureOneService(PackageTemplate $template): void
    {
        if ($template->service_id === null && $template->is_active) {
            throw ValidationException::withMessages([
                'service_id' => ['Выберите услугу: пакет действует только на одну. Старый шаблон без услуги можно только отключить.'],
            ]);
        }
    }

    public function destroy(): JsonResponse
    {
        return response()->json(['message' => 'Удаление шаблонов запрещено. Отключите шаблон, чтобы сохранить историю.'], 409);
    }
}
