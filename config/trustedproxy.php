<?php

/*
 * Proxies whose X-Forwarded-* headers are believed (client IP, HTTPS, host, port).
 * Read by Laravel's TrustProxies middleware. Nothing is trusted unless TRUSTED_PROXIES says so:
 * a comma-separated list of IPs or CIDR ranges. "*" trusts whoever connects, and is safe only when
 * the application cannot be reached except through a proxy that sets these headers itself.
 */

$proxies = trim((string) env('TRUSTED_PROXIES', ''));

return [
    // An empty array, not null: with null Laravel may pick proxies by itself on some hosting platforms.
    'proxies' => $proxies === '*'
        ? '*'
        : array_values(array_filter(array_map('trim', explode(',', $proxies)), static fn (string $proxy): bool => $proxy !== '')),
];
