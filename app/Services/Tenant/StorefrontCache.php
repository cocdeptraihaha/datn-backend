<?php

namespace App\Services\Tenant;

use App\Services\Search\VietnameseSemanticFilter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class StorefrontCache
{
    public static function indexKey(string $fingerprint): string
    {
        return 'tenant_'.tenant('id').'_v'.static::version().'_catalog_json_v3_products_index_'.$fingerprint;
    }

    public static function productKey(string|int $identifier): string
    {
        return 'tenant_'.tenant('id').'_v'.static::version().'_catalog_json_v2_product_'.$identifier;
    }

    public static function searchKey(string $fingerprint, string $model = 'default'): string
    {
        return 'search:'.(tenant('id') ?? 'central').':'.static::version().':'.$model.':category_tree_v2:'.VietnameseSemanticFilter::cacheSignature().':'.$fingerprint;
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

    public static function invalidate(): void
    {
        Cache::forever(static::versionKey(), (string) Str::uuid());
    }

    protected static function versionKey(): string
    {
        return 'tenant_'.tenant('id').'_storefront_generation';
    }
}
