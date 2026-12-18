<?php

namespace App\Services\Tenant;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Cache keys + invalidation for the public storefront product endpoints.
 *
 * Every key carries a fixed payload-version segment (catalog_json_v2), so
 * responses cached in an older, non-JSON-safe format are skipped
 * immediately after a deploy without flushing the cache.
 *
 * The configured cache store (file) does not support tags, so a per-tenant
 * version stamp is embedded in every key. Bumping the version makes all
 * previous entries unreachable without flushing the whole application cache.
 */
class StorefrontCache
{
    public static function indexKey(string $fingerprint): string
    {
        return 'tenant_'.tenant('id').'_v'.static::version().'_catalog_json_v2_products_index_'.$fingerprint;
    }

    public static function productKey(string|int $identifier): string
    {
        return 'tenant_'.tenant('id').'_v'.static::version().'_catalog_json_v2_product_'.$identifier;
    }

    public static function searchKey(string $fingerprint, string $model = 'default'): string
    {
        return 'search:'.(tenant('id') ?? 'central').':'.static::version().':'.$model.':'.$fingerprint;
    }

    public static function version(): string
    {
        $key = static::versionKey();
        $stored = Cache::get($key);

        if (is_string($stored) && $stored !== '') {
            return $stored;
        }

        $candidate = (string) Str::uuid();

        if (Cache::add($key, $candidate, 2592000)) {
            return $candidate;
        }

        $winner = Cache::get($key);

        if (is_string($winner) && $winner !== '') {
            return $winner;
        }

        return (string) Str::uuid();
    }

    /**
     * Invalidate every cached storefront product response for this tenant.
     */
    public static function invalidate(): void
    {
        Cache::forever(static::versionKey(), (string) Str::uuid());
    }

    protected static function versionKey(): string
    {
        return 'tenant_'.tenant('id').'_storefront_generation';
    }
}
