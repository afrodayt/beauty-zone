<?php

namespace App\Http\Controllers;

use App\Http\Requests\Site\SiteInquiryRequest;
use App\Models\SiteServiceContent;
use App\Services\Site\ServiceCatalog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class SiteController extends Controller
{
    private const SITE_NAME = 'Beauty Zone Poprad';

    // The catalog is injected per action, not in the constructor: Laravel keeps a controller instance
    // on its route, and the price list must be read fresh for every request.

    public function home(ServiceCatalog $catalog): View
    {
        return view('welcome', ['pageData' => [...$this->pageData($catalog, 'home'), 'prices' => $catalog->priceList(), 'inquiry' => $this->inquiryData()]]);
    }

    public function services(ServiceCatalog $catalog): View
    {
        return view('site', [
            'title' => 'Služby | '.self::SITE_NAME,
            'description' => 'Služby Beauty Zone v Poprade: epilácia, ošetrenia tváre a tela, obočie a permanentný make-up.',
            'pageData' => $this->pageData($catalog, 'services'),
        ]);
    }

    public function service(ServiceCatalog $catalog, string $slug): View
    {
        $service = $catalog->findServiceBySlug($slug);
        abort_if($service === null, 404);

        return view('site', [
            'title' => $service['name'].' | '.self::SITE_NAME,
            'description' => $service['summary'],
            'pageData' => [
                ...$this->pageData($catalog, 'service'),
                'serviceId' => $service['id'],
                'serviceDescription' => SiteServiceContent::descriptionFor($service['id']),
                // Only items in a promotion now; the whole price list stays on the Cenník.
                'promotedPrices' => $catalog->promotedPrices($service['id']),
            ],
        ]);
    }

    public function pricing(ServiceCatalog $catalog): View
    {
        return view('site', [
            'title' => 'Cenník | '.self::SITE_NAME,
            'description' => 'Cenník služieb Beauty Zone v Poprade.',
            'pageData' => [...$this->pageData($catalog, 'pricing'), 'prices' => $catalog->priceList()],
        ]);
    }

    /**
     * Order form. "?sluzba={slug}&polozka={price id}" preselects a service and a Cenník item;
     * an unknown or hidden choice is ignored. Amounts are sent only for the items the form offers.
     */
    public function inquiry(Request $request, ServiceCatalog $catalog): View
    {
        $slug = $request->query('sluzba');
        $service = is_string($slug) ? $catalog->findServiceBySlug($slug) : null;

        $priceId = $request->query('polozka');
        $price = $service !== null && is_string($priceId)
            ? $catalog->findVisiblePrice($service['id'], $priceId)
            : null;

        return view('site', [
            'title' => 'Objednať sa | '.self::SITE_NAME,
            'description' => 'Nechajte nám kontakt a termín v Beauty Zone v Poprade dohodneme telefonicky.',
            'pageData' => [
                ...$this->pageData($catalog, 'inquiry'),
                'prices' => $catalog->priceList(),
                'inquiry' => $this->inquiryData($service['id'] ?? null, $price['id'] ?? null),
            ],
        ]);
    }

    private function inquiryData(?string $serviceId = null, ?string $priceId = null): array
    {
        $today = SiteInquiryRequest::today();

        return [
            'submitUrl' => route('site.inquiry.store', absolute: false),
            'availabilityUrl' => route('site.inquiry.availability', absolute: false),
            'serviceId' => $serviceId,
            'priceId' => $priceId,
            'dateMin' => $today->toDateString(),
            'dateMax' => $today->addYear()->toDateString(),
            'commentMax' => SiteInquiryRequest::COMMENT_MAX,
        ];
    }

    /**
     * @return array{page: string, catalog: array<string, mixed>}
     */
    private function pageData(ServiceCatalog $catalog, string $page): array
    {
        return ['page' => $page, 'catalog' => $catalog->publicCatalog()];
    }
}
