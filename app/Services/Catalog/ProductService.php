<?php

namespace App\Services\Catalog;

use App\Jobs\GenerateProductEmbedding;
use App\Models\Product;
use App\Models\Tenant;
use App\Services\Platform\QuotaService;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductService
{
    public function __construct(
        private readonly ProductVariantService $variants,
        private readonly QuotaService $quotas,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function create(array $validated): Product
    {
        $create = function () use ($validated): Product {
            return DB::transaction(function () use ($validated): Product {
                // Resolve the final slug while the tenant's quota lock is held.
                $slug = $validated['slug'] ?? Str::slug($validated['name']);
                $baseSlug = $slug;
                $counter = 1;

                while (Product::where('slug', $slug)->exists()) {
                    $slug = "{$baseSlug}-{$counter}";
                    $counter++;
                }

                $product = Product::create([
                    'category_id' => $validated['category_id'] ?? null,
                    'name' => $validated['name'],
                    'slug' => $slug,
                    'description' => $validated['description'] ?? null,
                    'brand' => $validated['brand'] ?? null,
                    'base_price' => $validated['base_price'] ?? 0,
                    'specs' => $validated['specs'] ?? null,
                    'is_active' => $validated['is_active'] ?? true,
                ]);

                if (! empty($validated['variants'])) {
                    foreach ($validated['variants'] as $variantData) {
                        $this->variants->createVariantForProduct($product, $variantData);
                    }
                }

                return $product;
            });
        };

        $tenantId = tenant('id');
        $tenant = $tenantId ? Tenant::query()->find($tenantId) : null;

        // Keep the tenant write inside enforce()'s central lock so two requests
        // racing for the last quota slot cannot both pass the check.
        if ($tenant === null) {
            throw ValidationException::withMessages(['subscription' => ['Không xác định được gói dịch vụ của cửa hàng.']]);
        }

        $product = $this->quotas->enforce($tenant, 'products', 1, $create);

        StorefrontCache::invalidate();

        return $product;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(Product $product, array $validated): Product
    {
        if (isset($validated['name']) && empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['name']);
        }

        $variantsInput = $validated['variants'] ?? null;
        unset($validated['variants']);

        DB::transaction(function () use ($product, $validated, $variantsInput): void {
            $product->update($validated);

            if (is_array($variantsInput)) {
                $this->variants->syncVariantsFromPayload($product, $variantsInput);
            } elseif (isset($validated['base_price'])) {
                // Simple products keep their auto-created default variant in
                // sync with the base price (the UI promises this behaviour).
                $this->variants->syncDefaultVariantPrice($product, (float) $validated['base_price']);
            }
        });

        StorefrontCache::invalidate();

        if (is_array($variantsInput)) {
            GenerateProductEmbedding::dispatchForTenant(tenant('id'), (int) $product->id);
        }

        return $product;
    }
}
