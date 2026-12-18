<?php

namespace App\Observers;

use App\Jobs\GenerateProductEmbedding;
use App\Models\ProductVariant;

class ProductVariantObserver
{
    private const CONTENT_FIELDS = [
        'options_summary',
        'is_active',
    ];

    public function created(ProductVariant $variant): void
    {
        GenerateProductEmbedding::dispatchForTenant(tenant('id'), (int) $variant->product_id);
    }

    public function updated(ProductVariant $variant): void
    {
        if (! $variant->wasChanged(self::CONTENT_FIELDS)) {
            return;
        }

        GenerateProductEmbedding::dispatchForTenant(tenant('id'), (int) $variant->product_id);
    }

    public function deleted(ProductVariant $variant): void
    {
        GenerateProductEmbedding::dispatchForTenant(tenant('id'), (int) $variant->product_id);
    }
}
