<?php

namespace App\Support;

use App\Models\Tenant;

final class TenantStoreUrl
{
    public static function forTenant(Tenant $tenant): string
    {
        $domain = $tenant->preferredDomain();

        return $domain === null ? '' : self::forDomain($domain);
    }

    public static function forDomain(string $domain): string
    {
        if ($domain === '') {
            return '';
        }

        [$scheme, $port] = self::schemeAndPort();

        return $scheme.'://'.$domain.($port !== null ? ':'.$port : '');
    }

    /**
     * @return array{0: string, 1: int|null}
     */
    private static function schemeAndPort(): array
    {
        $frontend = parse_url((string) config('app.frontend_url', 'http://localhost:3000'));
        $frontend = is_array($frontend) ? $frontend : [];

        $scheme = strtolower((string) ($frontend['scheme'] ?? ''));
        $scheme = $scheme !== '' ? $scheme : 'http';
        $port = isset($frontend['port']) ? (int) $frontend['port'] : null;
        $host = strtolower((string) ($frontend['host'] ?? ''));

        $root = TenantDomains::currentRoot();

        if (! self::isLocalHost($root) && ($host === '' || self::isLocalHost($host))) {
            return ['https', null];
        }

        return [$scheme, $port];
    }

    private static function isLocalHost(string $host): bool
    {
        $host = trim(strtolower($host), '[]');

        return $host === ''
            || $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '::1'
            || str_ends_with($host, '.localhost');
    }
}
