<?php

namespace App\Services\Site;

/**
 * Whether search engines may index this installation, and the trusted origin of its public URLs.
 * Both come only from the configuration (config/seo.php), never from the request's Host.
 */
final class SiteIndexing
{
    public const NOINDEX = 'noindex, nofollow';

    // Names that never belong to a public site (RFC 2606, RFC 6761 and usual local networks).
    private const LOCAL_SUFFIXES = [
        'local', 'localhost', 'test', 'example', 'invalid', 'internal', 'lan', 'home', 'corp', 'home.arpa',
        'example.com', 'example.org', 'example.net',
    ];

    /**
     * "https://domain" without a trailing slash; null when it is not set or not a plain public HTTPS origin.
     */
    public function origin(): ?string
    {
        $value = config('seo.canonical_origin');
        if (! is_string($value)) {
            return null;
        }

        // Host name only: no user, port, path, query, fragment or IP address (the last label has letters).
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        if (preg_match("~^https://((?:{$label}\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59}))/?$~iD", trim($value), $match) !== 1) {
            return null;
        }

        $host = strtolower($match[1]);
        if (strlen($host) > 253) {
            return null;
        }
        foreach (self::LOCAL_SUFFIXES as $suffix) {
            if (str_ends_with('.'.$host, '.'.$suffix)) {
                return null;
            }
        }

        return 'https://'.$host;
    }

    public function isAllowed(): bool
    {
        return $this->blockedBy() === null;
    }

    /**
     * The first reason why the site is closed to search engines; null when it is open.
     */
    public function blockedBy(): ?string
    {
        return match (true) {
            // A missing APP_ENV also reports "production", so it must have been set explicitly (config/seo.php).
            ! app()->environment('production') || config('seo.explicit_production') !== true => 'environment',
            ! filter_var(config('seo.indexing_enabled'), FILTER_VALIDATE_BOOLEAN) => 'disabled',
            $this->origin() === null => 'origin',
            default => null,
        };
    }

    /**
     * Absolute public URL of a path ("/sluzby"), or null without a trusted origin.
     */
    public function url(string $path): ?string
    {
        $origin = $this->origin();

        return $origin === null ? null : $origin.'/'.ltrim($path, '/');
    }
}
