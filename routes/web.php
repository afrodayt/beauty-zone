<?php

use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\SiteController;
use Illuminate\Support\Facades\Route;

Route::get('/', [SiteController::class, 'home'])->name('home');
Route::get('/sluzby', [SiteController::class, 'services'])->name('site.services');
Route::get('/sluzby/{slug}', [SiteController::class, 'service'])
    ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->name('site.service');
Route::get('/cennik', [SiteController::class, 'pricing'])->name('site.pricing');

Route::get('/admin/login', [AuthController::class, 'create'])->name('login');
Route::post('/admin/login', [AuthController::class, 'store'])->name('login.store');
Route::post('/admin/logout', [AuthController::class, 'destroy'])->middleware('auth')->name('logout');

Route::view('/admin/{any?}', 'admin')
    ->where('any', '^(?!login(?:/|$)).*')
    ->middleware('auth')
    ->name('admin.index');
