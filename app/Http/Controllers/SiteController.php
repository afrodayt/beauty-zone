<?php

namespace App\Http\Controllers;

use App\Http\Requests\Site\SiteInquiryRequest;
use App\Services\Site\ServiceCatalog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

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
     * Order form. "?sluzba={slug}&polozka={price id}" preselects a service and a Cenník item;
     * an unknown or hidden choice is ignored. Amounts are sent only for the items the form offers.
     */
    public function inquiry(Request $request): View
    {
        $slug = $request->query('sluzba');
        $service = is_string($slug) ? $this->catalog->findServiceBySlug($slug) : null;

        $priceId = $request->query('polozka');
        $price = $service !== null && is_string($priceId)
            ? $this->catalog->findVisiblePrice($service['id'], $priceId)
            : null;

        $today = SiteInquiryRequest::today();

        return view('site', [
            'title' => 'Objednať sa | '.self::SITE_NAME,
            'description' => 'Nechajte nám kontakt a termín v Beauty Zone v Poprade dohodneme telefonicky.',
            'pageData' => [
                ...$this->pageData('inquiry'),
                'prices' => $this->catalog->priceList(),
                'inquiry' => [
                    'submitUrl' => route('site.inquiry.store', absolute: false),
                    'serviceId' => $service['id'] ?? null,
                    'priceId' => $price['id'] ?? null,
                    'dateMin' => $today->toDateString(),
                    'dateMax' => $today->addYear()->toDateString(),
                    'commentMax' => SiteInquiryRequest::COMMENT_MAX,
                ],
            ],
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
