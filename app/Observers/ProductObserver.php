<?php

namespace App\Observers;

use App\Jobs\GenerateProductEmbedding;
use App\Models\Product;
use App\Models\ProductEmbedding;
use App\Services\Tenant\StorefrontCache;

class ProductObserver
{
    private const CONTENT_FIELDS = [
        'name',
        'description',
        'brand',
        'category_id',
        'specs',
        'is_active',
    ];

    public function created(Product $product): void
    {
        GenerateProductEmbedding::dispatchForTenant(tenant('id'), (int) $product->id);
    }

    public function updated(Product $product): void
    {
        if (! $product->wasChanged(self::CONTENT_FIELDS)) {
            return;
        }

        GenerateProductEmbedding::dispatchForTenant(tenant('id'), (int) $product->id);
    }

    public function deleted(Product $product): void
    {
        if (! GenerateProductEmbedding::indexingEnabled()) {
            return;
        }

        $deleted = ProductEmbedding::query()->where('product_id', $product->id)->delete();

        if ($deleted > 0) {
            StorefrontCache::invalidate();
        }
    }
}
