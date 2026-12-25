<?php

namespace App\Services\Catalog;

use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\Inventory\InventoryService;

class StorefrontProductPresenter
{
    public function __construct(
        private readonly InventoryService $inventory,
    ) {}

    /**
     * Eager-load relations shared by every storefront product card.
     *
     * @return array<int|string, string|\Closure>
     */
    public function relations(): array
    {
        return [
            'category',
            'images.media',
            'thumbnail.media',
            'variants' => function ($q) {
                $q->where('is_active', true)->with('attributeValues.attribute');
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function normalize(Product $product, bool $withAvailability = true): array
    {
        $payload = $this->payload($product);

        return $withAvailability ? $this->withAvailability($payload) : $payload;
    }

    /**
     * Normalize ordered products and load variant availability in one batch.
     *
     * @param  iterable<int, Product>  $products
     * @return array<int, array<string, mixed>>
     */
    public function normalizeMany(iterable $products): array
    {
        $payloads = [];
        $variantIds = [];

        foreach ($products as $product) {
            $payload = $this->payload($product);
            foreach ($payload['variants'] ?? [] as $variant) {
                $variantIds[] = (int) $variant['id'];
            }
            $payloads[] = $payload;
        }

        if ($variantIds === []) {
            return $payloads;
        }

        $available = $this->inventory->availableForMany(array_values(array_unique($variantIds)));

        return array_map(fn (array $payload): array => $this->applyAvailability($payload, $available), $payloads);
    }

    /**
     * Overlay the authoritative available quantity onto a product payload.
     *
     * Storefront availability must be the same number the cart and merchant
     * enforce (active inventory levels), not a second source of truth.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function withAvailability(array $payload): array
    {
        $variantIds = array_map(fn (array $variant): int => (int) $variant['id'], $payload['variants'] ?? []);

        if ($variantIds === []) {
            return $payload;
        }

        return $this->applyAvailability($payload, $this->inventory->availableForMany($variantIds));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Product $product): array
    {
        return json_decode(
            json_encode(ProductResource::make($product)->resolve(), JSON_THROW_ON_ERROR),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, int>  $available
     * @return array<string, mixed>
     */
    private function applyAvailability(array $payload, array $available): array
    {
        foreach ($payload['variants'] ?? [] as $index => $variant) {
            $id = (int) $variant['id'];
            $payload['variants'][$index]['stock_quantity'] = $available[$id] ?? 0;
            $payload['variants'][$index]['available'] = $available[$id] ?? 0;
        }

        return $payload;
    }
}
