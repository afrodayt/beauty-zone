<?php

namespace App\Providers;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Site\ServiceCatalog;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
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

        // Site inquiries hold client personal data: admins only, checked on the server.
        Gate::define('view-site-inquiries', static fn (User $user): bool => $user->role === UserRole::ADMIN);
    }
}
