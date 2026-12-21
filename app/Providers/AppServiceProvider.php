<?php

namespace App\Providers;

use App\Services\Site\ServiceCatalog;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ServiceCatalog::class, static fn (): ServiceCatalog => new ServiceCatalog(
            config('site_catalog', [])
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
