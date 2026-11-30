<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Http\Responses\ApiResponse;
use App\Models\Category;
use App\Models\Product;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class TenantProductController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $cacheKey = StorefrontCache::indexKey(md5(json_encode($request->all())));

        $products = Cache::remember($cacheKey, now()->addMinutes(15), function () use ($request) {
            $query = Product::query()
                ->where('is_active', true)
                ->with([
                    'category',
                    'images.media',
                    'thumbnail.media',
                    'variants' => function ($q) {
                        $q->where('is_active', true)->with('attributeValues.attribute');
                    },
                ]);

            if ($request->filled('category_id')) {
                $query->where('category_id', $request->input('category_id'));
            }

            if ($request->filled('category_slug')) {
                $category = Category::where('slug', $request->input('category_slug'))->first();
                if ($category) {
                    $query->where('category_id', $category->id);
                }
            }

            if ($request->filled('search')) {
                $search = $request->input('search');
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'ilike', "%{$search}%")
                        ->orWhere('brand', 'ilike', "%{$search}%");
                });
            }

            $sort = $request->input('sort', 'latest');
            if ($sort === 'price_asc') {
                $query->orderBy('base_price', 'asc');
            } elseif ($sort === 'price_desc') {
                $query->orderBy('base_price', 'desc');
            } else {
                $query->latest();
            }

            // Cache only pure JSON-compatible arrays. The configured cache
            // store refuses to unserialize PHP objects
            // (config('cache.serializable_classes') is a 3-class allowlist
            // that does not include Product/Resource), and a top-level
            // resolve() still leaves nested resources and timestamps as
            // objects. normalizeProduct() JSON round-trips the resource so
            // cold and warm responses are identical.
            return $query->paginate($request->input('per_page', 12))
                ->through(fn (Product $product) => $this->normalizeProduct($product))
                ->toArray();
        });

        return ApiResponse::paginatedArray($products, [
            'tenant' => tenant('id'),
            'tenant_id' => tenant('id'),
        ]);
    }

    public function show(string $identifier): JsonResponse
    {
        $cacheKey = StorefrontCache::productKey($identifier);

        $product = Cache::remember($cacheKey, now()->addMinutes(15), function () use ($identifier) {
            return $this->normalizeProduct(
                Product::query()
                    ->where('is_active', true)
                    ->where(function ($q) use ($identifier) {
                        if (is_numeric($identifier)) {
                            $q->where('id', (int) $identifier);
                        } else {
                            $q->where('slug', $identifier);
                        }
                    })
                    ->with([
                        'category',
                        'images.media',
                        'thumbnail.media',
                        'variants' => function ($q) {
                            $q->where('is_active', true)->with('attributeValues.attribute');
                        },
                    ])
                    ->firstOrFail()
            );
        });

        return ApiResponse::entity($product, null, ['tenant' => tenant('id')]);
    }

    /**
     * Convert a product resource into a plain array with no objects left at
     * any depth, so it can be safely serialized by the cache store.
     */
    private function normalizeProduct(Product $product): array
    {
        return json_decode(
            json_encode(ProductResource::make($product)->resolve(), JSON_THROW_ON_ERROR),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }
}
