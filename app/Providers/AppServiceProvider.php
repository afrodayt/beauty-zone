<?php

namespace App\Providers;

use App\Services\Site\ServiceCatalog;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
        // Public order form: enough for retries and corrections, not for flooding.
        RateLimiter::for('site-inquiry', static fn (Request $request): Limit => Limit::perMinute(10)->by((string) $request->ip()));
    }
}
