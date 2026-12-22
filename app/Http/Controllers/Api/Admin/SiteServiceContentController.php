<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SiteServiceContentUpdateRequest;
use App\Models\SiteServiceContent;
use App\Services\Site\ServiceCatalog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Public texts of the site services in the admin ("Услуги и цены" → "Описания"). Admins only (route gate).
 *
 * The list of services is fixed by config/site_catalog.php; only their texts are edited here.
 */
class SiteServiceContentController extends Controller
{
    public function index(): JsonResponse
    {
        $saved = SiteServiceContent::query()->get()->keyBy('service_id');

        return response()->json([
            'services' => array_map(
                fn (array $service): array => $this->item($service, $saved->get($service['id'])),
                config('site_catalog.services', [])
            ),
            'limits' => [
                'summary' => ServiceCatalog::TEXT_MAX,
                'description' => SiteServiceContentUpdateRequest::DESCRIPTION_MAX,
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function update(SiteServiceContentUpdateRequest $request, string $serviceId): JsonResponse
    {
        $service = collect(config('site_catalog.services', []))->firstWhere('id', $serviceId);
        abort_if($service === null, 404);

        // A text equal to the default is not stored, so it keeps following the config.
        $summary = $request->validated('summary');
        $description = $request->validated('description');
        $texts = [
            'summary' => $summary === $service['summary'] ? null : $summary,
            'description' => $description === SiteServiceContent::defaultDescription() ? null : $description,
        ];

        $saved = $this->save($serviceId, $request->integer('lock_version'), $texts);

        if ($saved === null) {
            return response()->json([
                'code' => 'stale',
                'message' => 'Это описание уже изменили в другом окне. Проверьте актуальный текст и сохраните ещё раз.',
                'item' => $this->item($service, SiteServiceContent::query()->find($serviceId)),
            ], 409);
        }

        return response()->json(['data' => $this->item($service, $saved)]);
    }

    /**
     * Saves only if nobody else saved this service since the admin loaded it; null when somebody did.
     *
     * Returns exactly the version written here. The row is read back in the transaction of its update,
     * while the update still locks it: read later, it could already hold another admin's save, which
     * the editor would then take for its own.
     *
     * @param  array{summary: ?string, description: ?string}  $texts
     */
    private function save(string $serviceId, int $lockVersion, array $texts): ?SiteServiceContent
    {
        try {
            return DB::transaction(function () use ($serviceId, $lockVersion, $texts): ?SiteServiceContent {
                if ($lockVersion === 0) {
                    return SiteServiceContent::query()->create(['service_id' => $serviceId, ...$texts]);
                }

                $updated = SiteServiceContent::query()
                    ->whereKey($serviceId)
                    ->where('lock_version', $lockVersion)
                    ->increment('lock_version', 1, $texts);

                return $updated > 0 ? SiteServiceContent::query()->findOrFail($serviceId) : null;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Two first saves at once: the other one created the row.
            return null;
        }
    }

    /**
     * @param  array{id: string, slug: string, name: string, summary: string}  $service
     * @return array<string, mixed>
     */
    private function item(array $service, ?SiteServiceContent $content): array
    {
        return [
            'id' => $service['id'],
            'name' => $service['name'],
            'url' => route('site.service', ['slug' => $service['slug']], absolute: false),
            'default_summary' => $service['summary'],
            'default_description' => SiteServiceContent::defaultDescription(),
            // null: the default text is shown on the site.
            'summary' => $content?->summary,
            'description' => $content?->description,
            'lock_version' => $content?->lock_version ?? 0,
            'updated_at' => $content?->updated_at?->toIso8601String(),
        ];
    }
}
