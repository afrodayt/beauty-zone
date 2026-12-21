<?php

namespace App\Http\Controllers;

use App\Services\Site\ServiceCatalog;
use Illuminate\Contracts\View\View;

class SiteController extends Controller
{
    private const SITE_NAME = 'Beauty Zone Poprad';

    public function __construct(private readonly ServiceCatalog $catalog) {}

    public function home(): View
    {
        return view('welcome', ['pageData' => $this->pageData('home')]);
    }

    public function services(): View
    {
        return view('site', [
            'title' => 'Služby | '.self::SITE_NAME,
            'description' => 'Služby Beauty Zone v Poprade: epilácia, ošetrenia tváre a tela, obočie a permanentný make-up.',
            'pageData' => $this->pageData('services'),
        ]);
    }

    public function service(string $slug): View
    {
        $service = $this->catalog->findServiceBySlug($slug);
        abort_if($service === null, 404);

        return view('site', [
            'title' => $service['name'].' | '.self::SITE_NAME,
            'description' => $service['summary'],
            'pageData' => [...$this->pageData('service'), 'serviceId' => $service['id']],
        ]);
    }

    public function pricing(): View
    {
        return view('site', [
            'title' => 'Cenník | '.self::SITE_NAME,
            'description' => 'Cenník služieb Beauty Zone v Poprade.',
            'pageData' => [...$this->pageData('pricing'), 'prices' => $this->catalog->priceList()],
        ]);
    }

    /**
     * @return array{page: string, catalog: array<string, mixed>}
     */
    private function pageData(string $page): array
    {
        return ['page' => $page, 'catalog' => $this->catalog->publicCatalog()];
    }
}
