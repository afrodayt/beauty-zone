<?php

use App\Http\Controllers\Api\Admin\CalendarController;
use App\Http\Controllers\Api\Admin\ClientController;
use App\Http\Controllers\Api\Admin\ClientPackageController;
use App\Http\Controllers\Api\Admin\DashboardController;
use App\Http\Controllers\Api\Admin\DeviceController;
use App\Http\Controllers\Api\Admin\ExpenseController;
use App\Http\Controllers\Api\Admin\FinanceController;
use App\Http\Controllers\Api\Admin\MetaController;
use App\Http\Controllers\Api\Admin\PackageTemplateController;
use App\Http\Controllers\Api\Admin\PaymentController;
use App\Http\Controllers\Api\Admin\ServiceController;
use App\Http\Controllers\Api\Admin\ShopProductController;
use App\Http\Controllers\Api\Admin\ShopReservationController;
use App\Http\Controllers\Api\Admin\SiteInquiryController;
use App\Http\Controllers\Api\Admin\SitePriceController;
use App\Http\Controllers\Api\Admin\SitePromotionController;
use App\Http\Controllers\Api\Admin\SiteSeoTextController;
use App\Http\Controllers\Api\Admin\SiteServiceContentController;
use App\Http\Controllers\Api\Admin\StatsController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\Admin\VisitController;
use App\Http\Middleware\EnsureShopTables;
use App\Http\Middleware\EnsureSitePricesTable;
use App\Http\Middleware\EnsureSitePromotionsTable;
use App\Http\Middleware\EnsureSiteSeoTextsTable;
use App\Http\Middleware\EnsureSiteServiceContentsTable;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->middleware(['web', 'auth'])->name('admin.')->group(function (): void {
    Route::get('meta', [MetaController::class, 'index'])->name('meta.index');

    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard.index');

    Route::get('calendar', [CalendarController::class, 'index'])->name('calendar.index');
    Route::post('calendar/quick-visit', [CalendarController::class, 'quickStore'])->name('calendar.quick-visit');

    Route::get('stats', [StatsController::class, 'index'])->middleware('can:manage-finance')->name('stats.index');
    Route::get('finance', [FinanceController::class, 'index'])->middleware('can:manage-finance')->name('finance.index');

    Route::get('clients/phone-matches', [ClientController::class, 'phoneMatches'])->name('clients.phone-matches');
    Route::apiResource('clients', ClientController::class)->withTrashed(['show']);
    Route::post('clients/{client}/restore', [ClientController::class, 'restore'])
        ->withTrashed()->middleware('can:manage-client-archive')->name('clients.restore');
    Route::apiResource('services', ServiceController::class);
    Route::post('services/{service}/restore', [ServiceController::class, 'restore'])
        ->withTrashed()->name('services.restore');
    Route::patch('services/{service}/required-device', [ServiceController::class, 'updateRequiredDevice'])
        ->name('services.required-device.update');
    Route::apiResource('devices', DeviceController::class);
    Route::apiResource('visits', VisitController::class);
    Route::apiResource('package-templates', PackageTemplateController::class)
        ->parameters(['package-templates' => 'packageTemplate'])
        ->middleware('can:manage-packages');
    Route::apiResource('client-packages', ClientPackageController::class)
        ->parameters(['client-packages' => 'clientPackage'])
        ->middlewareFor(['store', 'show', 'update', 'destroy'], 'can:manage-packages');
    // Taking a payment is open to a master; package payments are still checked in the controller.
    Route::apiResource('payments', PaymentController::class)
        ->middlewareFor(['index', 'show', 'update', 'destroy'], 'can:manage-finance');
    Route::apiResource('expenses', ExpenseController::class)->middleware('can:manage-finance');
    // Never let a MASTER enumerate accounts or create a privileged account.
    Route::apiResource('users', UserController::class)
        ->only(['index', 'store'])
        ->middleware('can:manage-user-accounts');
    Route::patch('users/{user}/booking', [UserController::class, 'updateBooking'])
        ->middleware('can:manage-user-accounts')->name('users.booking.update');
    Route::patch('users/{user}/schedule', [UserController::class, 'updateSchedule'])
        ->middleware('can:manage-user-accounts')->name('users.schedule.update');

    // Admins only (gate), the menu item alone is not a protection.
    Route::middleware('can:view-site-inquiries')->group(function (): void {
        Route::get('site-inquiries', [SiteInquiryController::class, 'index'])->name('site-inquiries.index');
        Route::get('site-inquiries/{siteInquiry}', [SiteInquiryController::class, 'show'])->name('site-inquiries.show');
        Route::patch('site-inquiries/{siteInquiry}/status', [SiteInquiryController::class, 'updateStatus'])
            ->name('site-inquiries.status.update');
        Route::post('site-inquiries/{siteInquiry}/visit', [SiteInquiryController::class, 'storeVisit'])
            ->name('site-inquiries.visit.store');
    });

    // Public price list (Cenník and the order form); admins only. Items are hidden, never deleted.
    // Without the site_prices table (migration not run yet) the editor answers 503 and saves nothing.
    // The order of one service's items is saved separately and atomically (drag and drop in the editor).
    Route::post('site-prices/reorder', [SitePriceController::class, 'reorder'])
        ->middleware(['can:manage-site-prices', EnsureSitePricesTable::class])
        ->name('site-prices.reorder');
    Route::apiResource('site-prices', SitePriceController::class)
        ->only(['index', 'store', 'update'])
        ->parameters(['site-prices' => 'sitePrice'])
        ->middleware(['can:manage-site-prices', EnsureSitePricesTable::class]);

    // Promotions of public price items ("Акции"); admins only, the same gate as the prices.
    // Shown on the site while they apply. Switched off, never deleted.
    Route::middleware(['can:manage-site-prices', EnsureSitePromotionsTable::class])->group(function (): void {
        Route::get('site-promotions', [SitePromotionController::class, 'index'])->name('site-promotions.index');
        Route::post('site-promotions', [SitePromotionController::class, 'store'])->name('site-promotions.store');
        Route::patch('site-promotions/{sitePromotion}', [SitePromotionController::class, 'update'])
            ->name('site-promotions.update');
        Route::post('site-promotions/{sitePromotion}/disable', [SitePromotionController::class, 'disable'])
            ->name('site-promotions.disable');
        Route::post('site-promotions/{sitePromotion}/enable', [SitePromotionController::class, 'enable'])
            ->name('site-promotions.enable');
    });

    // Public service texts; admins only. The services themselves are fixed by the catalog config.
    Route::middleware(['can:manage-site-service-contents', EnsureSiteServiceContentsTable::class])->group(function (): void {
        Route::get('site-service-contents', [SiteServiceContentController::class, 'index'])
            ->name('site-service-contents.index');
        Route::patch('site-service-contents/{serviceId}', [SiteServiceContentController::class, 'update'])
            ->name('site-service-contents.update');
    });

    // Titles and descriptions of the public pages for search engines; admins only.
    Route::middleware(['can:manage-site-seo', EnsureSiteSeoTextsTable::class])->group(function (): void {
        Route::get('site-seo-texts', [SiteSeoTextController::class, 'index'])->name('site-seo-texts.index');
        Route::patch('site-seo-texts/{page}', [SiteSeoTextController::class, 'update'])->name('site-seo-texts.update');
    });

    // Cosmetics ("Товары", "Резервы"); admins only. Products are hidden, never deleted.
    Route::middleware(['can:manage-shop', EnsureShopTables::class])
        ->where(['product' => '[0-9]{1,18}', 'reservation' => '[0-9]{1,18}'])
        ->group(function (): void {
            Route::get('shop-products', [ShopProductController::class, 'index'])->name('shop-products.index');
            Route::post('shop-products', [ShopProductController::class, 'store'])->name('shop-products.store');
            Route::patch('shop-products/{product}', [ShopProductController::class, 'update'])->name('shop-products.update');
            Route::post('shop-products/{product}/stock', [ShopProductController::class, 'stock'])->name('shop-products.stock');
            Route::post('shop-products/{product}/photo', [ShopProductController::class, 'storePhoto'])->name('shop-products.photo.store');
            Route::delete('shop-products/{product}/photo', [ShopProductController::class, 'destroyPhoto'])->name('shop-products.photo.destroy');

            Route::get('shop-reservations', [ShopReservationController::class, 'index'])->name('shop-reservations.index');
            Route::post('shop-reservations/{reservation}/confirm', [ShopReservationController::class, 'confirm'])->name('shop-reservations.confirm');
            Route::post('shop-reservations/{reservation}/cancel', [ShopReservationController::class, 'cancel'])->name('shop-reservations.cancel');
            Route::post('shop-reservations/{reservation}/hand-over', [ShopReservationController::class, 'handOver'])->name('shop-reservations.hand-over');
            Route::patch('shop-reservations/{reservation}/pickup', [ShopReservationController::class, 'pickup'])->name('shop-reservations.pickup');
        });
});
