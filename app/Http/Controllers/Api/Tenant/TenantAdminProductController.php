<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreProductRequest;
use App\Http\Requests\Tenant\StoreProductVariantRequest;
use App\Http\Requests\Tenant\UpdateProductRequest;
use App\Http\Requests\Tenant\UpdateProductVariantRequest;
use App\Http\Resources\ProductResource;
use App\Http\Resources\ProductVariantResource;
use App\Http\Responses\ApiResponse;
use App\Jobs\GenerateProductEmbedding;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Services\Platform\QuotaService;
use App\Services\Tenant\ProductVariantService;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TenantAdminProductController extends Controller
{
    public function __construct(private readonly ProductVariantService $variants) {}

    public function index(Request $request): JsonResponse
    {
        $query = Product::with(['category', 'thumbnail.media', 'variants.attributeValues.attribute']);

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('category_slug')) {
            $category = Category::where('slug', $request->input('category_slug'))->first();

            if ($category) {
                $query->where('category_id', $category->id);
            }
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('brand', 'like', "%{$search}%")
                    ->orWhereHas('variants', function ($vq) use ($search) {
                        $vq->where('sku', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN));
        }

        return ApiResponse::paginated(
            $query->latest()->paginate($request->integer('per_page', 20))
                ->through(fn (Product $product) => ProductResource::make($product)->resolve()),
        );
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $slug = $validated['slug'] ?? Str::slug($validated['name']);
        $baseSlug = $slug;
        $counter = 1;
        while (Product::where('slug', $slug)->exists()) {
            $slug = "{$baseSlug}-{$counter}";
            $counter++;
        }

        $create = function () use ($validated, $slug) {
            return DB::transaction(function () use ($validated, $slug) {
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
        $product = $tenant
            ? app(QuotaService::class)->enforce($tenant, 'products', 1, $create)
            : $create();

        StorefrontCache::invalidate();

        return ApiResponse::entity(
            ProductResource::make($product->load(['category', 'variants.attributeValues.attribute', 'images.media'])),
            'Tạo sản phẩm thành công',
            [],
            201,
        );
    }

    public function show(int $id): JsonResponse
    {
        $product = Product::with([
            'category',
            'images.media',
            'thumbnail.media',
            'variants.attributeValues.attribute',
        ])->findOrFail($id);

        return ApiResponse::item(ProductResource::make($product));
    }

    public function update(UpdateProductRequest $request, int $id): JsonResponse
    {
        $product = Product::findOrFail($id);

        $validated = $request->validated();

        if (isset($validated['name']) && empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['name']);
        }

        $variantsInput = $validated['variants'] ?? null;
        unset($validated['variants']);

        DB::transaction(function () use ($product, $validated, $variantsInput) {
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

        return ApiResponse::entity(
            ProductResource::make($product->load(['category', 'variants.attributeValues.attribute', 'images.media', 'thumbnail.media'])),
            'Cập nhật sản phẩm thành công',
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $product = Product::findOrFail($id);
        $product->delete();

        StorefrontCache::invalidate();

        return response()->json([
            'message' => 'Xóa sản phẩm thành công',
        ]);
    }

    public function storeVariant(StoreProductVariantRequest $request, int $id): JsonResponse
    {
        $product = Product::findOrFail($id);

        $variant = DB::transaction(function () use ($product, $request) {
            return $this->variants->createVariantForProduct($product, $request->validated());
        });

        StorefrontCache::invalidate();

        return ApiResponse::entity(
            ProductVariantResource::make($variant->load('attributeValues.attribute')),
            'Thêm biến thể sản phẩm thành công',
            [],
            201,
        );
    }

    public function updateVariant(UpdateProductVariantRequest $request, int $productId, int $variantId): JsonResponse
    {
        $variant = ProductVariant::where('product_id', $productId)->findOrFail($variantId);

        $validated = $request->validated();

        DB::transaction(function () use ($variant, $validated) {
            $variant->update([
                'sku' => $validated['sku'] ?? $variant->sku,
                'price' => $validated['price'] ?? $variant->price,
                'compare_at_price' => array_key_exists('compare_at_price', $validated) ? $validated['compare_at_price'] : $variant->compare_at_price,
                'stock_quantity' => $validated['stock_quantity'] ?? $variant->stock_quantity,
                'barcode' => $validated['barcode'] ?? $variant->barcode,
                'is_active' => $validated['is_active'] ?? $variant->is_active,
            ]);

            if (isset($validated['attribute_value_ids'])) {
                $this->variants->syncVariantAttributes($variant, $validated['attribute_value_ids']);
            }
        });

        StorefrontCache::invalidate();

        return ApiResponse::entity(
            ProductVariantResource::make($variant->fresh(['attributeValues.attribute'])),
            'Cập nhật biến thể thành công',
        );
    }

    public function destroyVariant(int $productId, int $variantId): JsonResponse
    {
        $variant = ProductVariant::where('product_id', $productId)->findOrFail($variantId);
        $variant->delete();

        StorefrontCache::invalidate();

        return response()->json([
            'message' => 'Xóa biến thể thành công',
        ]);
    }
}
