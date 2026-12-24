<?php

use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SiteInquiryController;
use Illuminate\Support\Facades\Route;

Route::get('/', [SiteController::class, 'home'])->name('home');
Route::get('/sluzby', [SiteController::class, 'services'])->name('site.services');
Route::get('/sluzby/{slug}', [SiteController::class, 'service'])
    ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->name('site.service');
Route::get('/cennik', [SiteController::class, 'pricing'])->name('site.pricing');
Route::get('/objednavka', [SiteController::class, 'inquiry'])->name('site.inquiry');
Route::get('/objednavka/dostupnost', [SiteInquiryController::class, 'availability'])->middleware('throttle:60,1')->name('site.inquiry.availability');
Route::post('/objednavka', [SiteInquiryController::class, 'store'])
    ->middleware('throttle:site-inquiry')
    ->name('site.inquiry.store');

Route::get('/admin/login', [AuthController::class, 'create'])->name('login');
Route::post('/admin/login', [AuthController::class, 'store'])->name('login.store');
Route::post('/admin/logout', [AuthController::class, 'destroy'])->middleware('auth')->name('logout');

Route::view('/admin/{any?}', 'admin')
    ->where('any', '^(?!login(?:/|$)).*')
    ->middleware('auth')
    ->name('admin.index');
