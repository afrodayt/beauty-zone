<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## First-run setup

There is no default account. After configuring the application and running the migrations, create the first administrator in an interactive terminal:

```bash
php artisan beauty:admin
```

The command asks for a name, e-mail and password (at least 12 characters, at most 72 bytes, not only spaces; input is hidden). The e-mail must be ASCII, and an address that differs from an existing one only in letter case counts as taken. It refuses to run noninteractively or when an administrator already exists, and never changes existing accounts. Concurrent runs are serialized through the `cache_locks` table of the application database, so the migrations must be applied. Accounts created earlier by the old seeders are left as they are: if one still has a default password, change it.

`php artisan db:seed` writes nothing. Demo data is opt-in (`php artisan db:seed --class=AdminDemoSeeder`), needs an existing administrator, and works only in the `local` or `testing` environment on a disposable SQLite database (in memory, or `storage/framework/testing/disposable-<name>.sqlite`).

## Deployment: trusted proxies and login limits

**Set `TRUSTED_PROXIES` before deploying behind a proxy or load balancer.** No proxy is trusted by default, so `X-Forwarded-*` headers are ignored. Behind a TLS-terminating proxy that means Laravel sees plain HTTP (wrong `http://` links and redirects) and takes the proxy address for every visitor, so all visitors share the per-IP limits.

- `TRUSTED_PROXIES=10.0.0.0/8,192.0.2.10`: comma-separated IPs or CIDR ranges of your proxies. Prefer this.
- `TRUSTED_PROXIES=*`: trusts whoever connects. Use it only after verifying that the application cannot be reached except through the proxy (e.g. the platform ingress, as on Railway), and that the proxy sets or appends `X-Forwarded-For` and overwrites the other `X-Forwarded-*` headers. Otherwise clients can spoof their address and HTTPS.

The value is read through `config/trustedproxy.php`, so rebuild the config cache (`php artisan config:cache`) after changing it. After deploying, check that generated links use `https://`. With a chain of several proxies, list all of them, or the address of an inner one is taken for the client.

The admin login allows 30 attempts per minute per IP, 5 per e-mail and IP, and 10 per e-mail from all addresses together; above that it answers `429` with `Retry-After`. The counters live in the application cache, which must be persistent and shared by all instances (not `array`). The account-wide limit also means that someone who keeps guessing from several addresses can delay the owner's login.

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
