<?php

namespace App\Providers;

use App\Enums\UserRole;
use App\Models\SitePrice;
use App\Models\SiteServiceContent;
use App\Models\User;
use App\Services\Site\PromotionPricing;
use App\Services\Site\ServiceCatalog;
use App\Support\ConcurrencyErrorDetector;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector as ConcurrencyErrorDetectorContract;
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
        $this->app->singleton(ConcurrencyErrorDetectorContract::class, ConcurrencyErrorDetector::class);

        // Not a singleton: every resolve reads the current price list, so an admin edit shows up
        // on the next page view and is checked by the next order form submit.
        $this->app->bind(ServiceCatalog::class, static function (): ServiceCatalog {
            // Short texts saved in the admin replace the config ones; ids, slugs and names do not change.
            $config = SiteServiceContent::overlay(config('site_catalog', []));

            // Before the site_prices migration (old schema) the whole price list comes from the config,
            // as before this table existed. Once the table exists it is the only source, even when empty.
            if (! SitePrice::tableExists()) {
                return new ServiceCatalog($config, $config['default_prices'] ?? []);
            }

            $serviceIds = array_values(array_filter(array_column($config['services'] ?? [], 'id'), 'is_string'));

            // Active promotions are added here, once for every page; without their table prices stay regular.
            return new ServiceCatalog($config, app(PromotionPricing::class)->withPromotions(
                SitePrice::catalogRows($serviceIds),
                CarbonImmutable::now(),
            ));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Public order form: enough for retries and corrections, not for flooding.
        RateLimiter::for('site-inquiry', static fn (Request $request): Limit => Limit::perMinute(10)->by((string) $request->ip()));

        // Admin login, by address only: a signed-in session does not get a counter of its own.
        RateLimiter::for('login-ip', static fn (Request $request): Limit => Limit::perMinute(30)->by((string) $request->ip()));

        // Account management changes trust boundaries and exposes login identifiers. Admins only.
        Gate::define('manage-user-accounts', static fn (User $user): bool => $user->role === UserRole::ADMIN);
        Gate::define('manage-client-archive', static fn (User $user): bool => $user->role === UserRole::ADMIN);
        // Templates, sales, terms, cancellation and payments of packages. A master only redeems a package in a visit.
        Gate::define('manage-packages', static fn (User $user): bool => $user->role === UserRole::ADMIN);
        Gate::define('manage-client-acquisition', static fn (User $user): bool => $user->role === UserRole::ADMIN);

        // Salon-wide reports, expenses (with salaries) and the payment journal. A master only records a payment.
        Gate::define('manage-finance', static fn (User $user): bool => $user->role === UserRole::ADMIN);

        // Site inquiries hold client personal data: admins only, checked on the server.
        Gate::define('view-site-inquiries', static fn (User $user): bool => $user->role === UserRole::ADMIN);

        // Public prices and their promotions are what clients see and confirm in the order form: admins only.
        Gate::define('manage-site-prices', static fn (User $user): bool => $user->role === UserRole::ADMIN);

        // Public service texts: admins only.
        Gate::define('manage-site-service-contents', static fn (User $user): bool => $user->role === UserRole::ADMIN);

        // Page titles and descriptions for search engines: admins only.
        Gate::define('manage-site-seo', static fn (User $user): bool => $user->role === UserRole::ADMIN);

        // Cosmetics: pickup requests with their own limit; products and reservations (client data) are for admins only.
        RateLimiter::for('shop-reservation', static fn (Request $request): Limit => Limit::perMinute(10)->by((string) $request->ip()));
        Gate::define('manage-shop', static fn (User $user): bool => $user->role === UserRole::ADMIN);
    }
}
