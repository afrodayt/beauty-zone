<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SiteSeoTextUpdateRequest;
use App\Models\SiteSeoText;
use App\Services\Site\SeoPages;
use App\Services\Site\SiteIndexing;
use App\Support\VersionedSave;
use Illuminate\Http\JsonResponse;

/**
 * Titles and descriptions of the public pages in the admin ("Услуги и цены" → "SEO"). Admins only (route gate).
 *
 * The list of pages is fixed (SeoPages); only their texts are edited here.
 */
class SiteSeoTextController extends Controller
{
    public function index(SeoPages $pages, SiteIndexing $indexing): JsonResponse
    {
        $saved = SiteSeoText::query()->get()->keyBy('page');

        return response()->json([
            'pages' => array_map(
                fn (array $page): array => $this->item($page, $saved->get($page['key'])),
                array_values($pages->all())
            ),
            'limits' => [
                'title' => SiteSeoText::TITLE_MAX,
                'description' => SiteSeoText::DESCRIPTION_MAX,
            ],
            // Read-only: changed in the server configuration.
            'indexing' => [
                'origin' => $indexing->origin(),
                'blocked_by' => $indexing->blockedBy(),
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function update(SiteSeoTextUpdateRequest $request, SeoPages $pages, string $page): JsonResponse
    {
        $target = $pages->all()[$page] ?? null;
        abort_if($target === null, 404);

        $saved = VersionedSave::save(SiteSeoText::class, $page, $request->integer('lock_version'), [
            'title' => $request->validated('title'),
            'description' => $request->validated('description'),
        ]);

        if ($saved === null) {
            return response()->json([
                'code' => 'stale',
                'message' => 'SEO этой страницы уже изменили в другом окне. Проверьте актуальный текст и сохраните ещё раз.',
                'item' => $this->item($target, SiteSeoText::query()->find($page)),
            ], 409);
        }

        return response()->json(['data' => $this->item($target, $saved)]);
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private function item(array $page, ?SiteSeoText $text): array
    {
        return [
            'id' => $page['key'],
            'name' => $page['name'],
            'url' => $page['path'],
            'default_title' => $page['title'],
            'default_description' => $page['description'],
            // null: the default text is used.
            'title' => $text?->title,
            'description' => $text?->description,
            'lock_version' => $text?->lock_version ?? 0,
            'updated_at' => $text?->updated_at?->toIso8601String(),
        ];
    }
}
