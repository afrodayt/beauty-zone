<?php

use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SiteInquiryController;
use App\Http\Middleware\EnsureShopTables;
use Illuminate\Support\Facades\Route;

Route::get('/', [SiteController::class, 'home'])->name('home');
Route::get('/sluzby', [SiteController::class, 'services'])->name('site.services');
Route::get('/sluzby/{slug}', [SiteController::class, 'service'])
    ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->name('site.service');
Route::get('/cennik', [SiteController::class, 'pricing'])->name('site.pricing');
Route::get('/objednavka', [SiteController::class, 'inquiry'])->name('site.inquiry');
Route::get('/objednavka/formular', [SiteController::class, 'inquiryForm'])->name('site.inquiry.form');
Route::get('/objednavka/dostupnost', [SiteInquiryController::class, 'availability'])->middleware('throttle:60,1')->name('site.inquiry.availability');
Route::post('/objednavka', [SiteInquiryController::class, 'store'])
    ->middleware('throttle:site-inquiry')
    ->name('site.inquiry.store');

// Cosmetics showcase with pickup requests (no cart, no payment).
Route::middleware(EnsureShopTables::class)->name('site.shop.')->group(function (): void {
    Route::get('/kozmetika', [ShopController::class, 'index'])->name('index');
    Route::post('/kozmetika/rezervacia', [ShopController::class, 'reserve'])
        ->middleware('throttle:shop-reservation')
        ->name('reserve');
    Route::get('/kozmetika/foto/{product}/{file}', [ShopController::class, 'photo'])
        ->where(['product' => '[0-9]{1,18}', 'file' => '[A-Za-z0-9]+\.(?:jpg|png|webp)'])
        ->name('photo');
});

// Not static files: closed to search engines unless config/seo.php allows indexing. No session or cookies.
Route::withoutMiddleware('web')->group(function (): void {
    Route::get('/robots.txt', [SeoController::class, 'robots'])->name('seo.robots');
    Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('seo.sitemap');
});

Route::get('/admin/login', [AuthController::class, 'create'])->name('login');
// Every attempt from one address; the limits per account are in AuthController.
Route::post('/admin/login', [AuthController::class, 'store'])
    ->middleware('throttle:login-ip')
    ->name('login.store');
Route::post('/admin/logout', [AuthController::class, 'destroy'])->middleware('auth')->name('logout');

Route::view('/admin/{any?}', 'admin')
    ->where('any', '^(?!login(?:/|$)).*')
    ->middleware('auth')
    ->name('admin.index');
