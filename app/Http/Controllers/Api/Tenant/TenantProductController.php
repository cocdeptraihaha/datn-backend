<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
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

            // Cache a plain array: the app's Redis cache does not unserialize
            // PHP objects (config('cache.serializable_classes') === false).
            return $query->paginate($request->input('per_page', 12))->toArray();
        });

        return response()->json([
            'tenant' => tenant('id'),
            'products' => $products,
        ]);
    }

    public function show(string $identifier): JsonResponse
    {
        $cacheKey = StorefrontCache::productKey($identifier);

        $product = Cache::remember($cacheKey, now()->addMinutes(15), function () use ($identifier) {
            return Product::query()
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
                ->toArray();
        });

        return response()->json([
            'tenant' => tenant('id'),
            'product' => $product,
        ]);
    }
}
