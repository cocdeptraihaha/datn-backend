<?php

namespace App\Observers;

use App\Jobs\GenerateProductEmbedding;
use App\Models\Category;
use App\Models\Product;
use App\Services\Tenant\StorefrontCache;

class CategoryObserver
{
    /**
     * @var array<int, int>
     */
    private array $deletionProductIds = [];

    public function created(Category $category): void
    {
        $this->invalidateStorefront();
    }

    public function updated(Category $category): void
    {
        if ($category->wasChanged(['name', 'slug', 'parent_id'])) {
            $this->invalidateStorefront();
        }

        if (! $category->wasChanged('name')) {
            return;
        }

        $this->dispatchForProducts($category);
    }

    public function deleting(Category $category): void
    {
        $this->deletionProductIds = Product::query()
            ->where('category_id', $category->id)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function deleted(Category $category): void
    {
        $this->invalidateStorefront();
        $tenantId = tenant('id');

        foreach ($this->deletionProductIds as $productId) {
            GenerateProductEmbedding::dispatchForTenant($tenantId, $productId);
        }

        $this->deletionProductIds = [];
    }

    private function invalidateStorefront(): void
    {
        if (tenant('id') !== null) {
            StorefrontCache::invalidate();
        }
    }

    private function dispatchForProducts(Category $category): void
    {
        $tenantId = tenant('id');

        Product::query()
            ->where('category_id', $category->id)
            ->chunkById(200, function ($products) use ($tenantId): void {
                foreach ($products as $product) {
                    GenerateProductEmbedding::dispatchForTenant($tenantId, (int) $product->id);
                }
            });
    }
}
