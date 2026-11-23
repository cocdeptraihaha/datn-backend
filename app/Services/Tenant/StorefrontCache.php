<?php

namespace App\Services\Tenant;

use Illuminate\Support\Facades\Cache;

/**
 * Cache keys + invalidation for the public storefront product endpoints.
 *
 * The configured cache store (file) does not support tags, so a per-tenant
 * version stamp is embedded in every key. Bumping the version makes all
 * previous entries unreachable without flushing the whole application cache.
 */
class StorefrontCache
{
    public static function indexKey(string $fingerprint): string
    {
        return 'tenant_'.tenant('id').'_v'.static::version().'_products_index_'.$fingerprint;
    }

    public static function productKey(string|int $identifier): string
    {
        return 'tenant_'.tenant('id').'_v'.static::version().'_product_'.$identifier;
    }

    public static function version(): int
    {
        return (int) Cache::get(static::versionKey(), 1);
    }

    /**
     * Invalidate every cached storefront product response for this tenant.
     */
    public static function invalidate(): void
    {
        Cache::forever(static::versionKey(), static::version() + 1);
    }

    protected static function versionKey(): string
    {
        return 'tenant_'.tenant('id').'_storefront_version';
    }
}
