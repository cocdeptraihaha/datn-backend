<?php

namespace App\Support;

final class HealthCheckDomains
{
    public static function hostname(?string $value): ?string
    {
        $host = self::syntacticHostname($value);

        return $host === null || self::isNonPublicAlias($host) ? null : $host;
    }

    /**
     * Classify legacy DNS aliases without granting permission to connect to them.
     * The network allowlist in hostname() still excludes all nonpublic suffixes.
     */
    public static function legacyNonPublicAlias(?string $value): ?string
    {
        $host = self::syntacticHostname($value);

        return $host !== null && self::isNonPublicAlias($host) ? $host : null;
    }

    public static function isUnderCurrentRoot(string $host): bool
    {
        $root = self::root();

        return $root !== null && ($host === $root || str_ends_with($host, '.'.$root));
    }

    private static function syntacticHostname(?string $value): ?string
    {
        if ($value === null || preg_match('/[\x00-\x20\x7f]/', $value) === 1) {
            return null;
        }

        $host = strtolower($value);
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        if (strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_IP) !== false
            || ! preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', $host)) {
            return null;
        }

        return $host;
    }

    private static function isNonPublicAlias(string $host): bool
    {
        return preg_match('/\.(?:localhost|local|internal|invalid|test|example|onion|lan)\z/', $host) === 1;
    }

    public static function root(): ?string
    {
        $root = config('tenancy.root_domain');

        return self::hostname(is_string($root) ? $root : null);
    }

    public static function api(): ?string
    {
        $api = config('tenancy.api_domain');
        $host = self::hostname(is_string($api) ? $api : null);
        $root = self::root();

        // Existing central API configuration only; never derive a URL from tenant data.
        return $root !== null && $host !== null && self::singleSubdomainOf($host, $root)
            ? $host : null;
    }

    public static function isManaged(string $host): bool
    {
        $root = self::root();

        return $root !== null
            && self::hostname($host) === $host
            && self::singleSubdomainOf($host, $root)
            && ! TenantDomains::isReserved($host);
    }

    private static function singleSubdomainOf(string $host, string $root): bool
    {
        $suffix = '.'.$root;

        return str_ends_with($host, $suffix)
            && ! str_contains(substr($host, 0, -strlen($suffix)), '.')
            && strlen($host) > strlen($suffix);
    }
}
