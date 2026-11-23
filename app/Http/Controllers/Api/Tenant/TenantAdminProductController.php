<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VariantAttributeValue;
use App\Services\Tenant\StorefrontCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TenantAdminProductController extends Controller
{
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

        $products = $query->latest()->paginate($request->integer('per_page', 20));

        return response()->json($products);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => 'nullable|exists:categories,id',
            'name' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'brand' => 'nullable|string|max:255',
            'base_price' => 'nullable|numeric|min:0',
            'specs' => 'nullable|array',
            'is_active' => 'nullable|boolean',
            'variants' => 'nullable|array',
            'variants.*.sku' => 'required|string|max:255|distinct',
            'variants.*.price' => 'required|numeric|min:0',
            'variants.*.compare_at_price' => 'nullable|numeric|min:0',
            'variants.*.stock_quantity' => 'nullable|integer|min:0',
            'variants.*.barcode' => 'nullable|string|max:255',
            'variants.*.attribute_value_ids' => 'nullable|array',
            'variants.*.attribute_value_ids.*' => 'exists:attribute_values,id',
        ]);

        $slug = $validated['slug'] ?? Str::slug($validated['name']);
        $baseSlug = $slug;
        $counter = 1;
        while (Product::where('slug', $slug)->exists()) {
            $slug = "{$baseSlug}-{$counter}";
            $counter++;
        }

        $product = DB::transaction(function () use ($validated, $slug) {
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
                    $this->createVariantForProduct($product, $variantData);
                }
            }

            return $product;
        });

        StorefrontCache::invalidate();

        return response()->json([
            'message' => 'Tạo sản phẩm thành công',
            'product' => $product->load(['category', 'variants.attributeValues.attribute', 'images.media']),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $product = Product::with([
            'category',
            'images.media',
            'thumbnail.media',
            'variants.attributeValues.attribute',
        ])->findOrFail($id);

        return response()->json($product);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $product = Product::findOrFail($id);

        $validated = $request->validate([
            'category_id' => 'nullable|exists:categories,id',
            'name' => 'sometimes|required|string|max:255',
            'slug' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'brand' => 'nullable|string|max:255',
            'base_price' => 'nullable|numeric|min:0',
            'specs' => 'nullable|array',
            'is_active' => 'nullable|boolean',
            'variants' => 'nullable|array',
            'variants.*.id' => 'nullable|integer',
            'variants.*.sku' => 'required_with:variants|string|max:255',
            'variants.*.price' => 'required_with:variants|numeric|min:0',
            'variants.*.compare_at_price' => 'nullable|numeric|min:0',
            'variants.*.stock_quantity' => 'nullable|integer|min:0',
            'variants.*.barcode' => 'nullable|string|max:255',
            'variants.*.is_active' => 'nullable|boolean',
            'variants.*.attribute_value_ids' => 'nullable|array',
            'variants.*.attribute_value_ids.*' => 'exists:attribute_values,id',
        ]);

        if (isset($validated['name']) && empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['name']);
        }

        $variantsInput = $validated['variants'] ?? null;
        unset($validated['variants']);

        DB::transaction(function () use ($product, $validated, $variantsInput) {
            $product->update($validated);

            if (is_array($variantsInput)) {
                $this->syncVariantsFromPayload($product, $variantsInput);
            } elseif (isset($validated['base_price'])) {
                // Simple products keep their auto-created default variant in
                // sync with the base price (the UI promises this behaviour).
                $this->syncDefaultVariantPrice($product, (float) $validated['base_price']);
            }
        });

        StorefrontCache::invalidate();

        return response()->json([
            'message' => 'Cập nhật sản phẩm thành công',
            'product' => $product->load(['category', 'variants.attributeValues.attribute', 'images.media', 'thumbnail.media']),
        ]);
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

    public function storeVariant(Request $request, int $id): JsonResponse
    {
        $product = Product::findOrFail($id);

        $validated = $request->validate([
            'sku' => 'required|string|max:255|unique:product_variants,sku',
            'price' => 'required|numeric|min:0',
            'compare_at_price' => 'nullable|numeric|min:0',
            'stock_quantity' => 'nullable|integer|min:0',
            'barcode' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
            'attribute_value_ids' => 'nullable|array',
            'attribute_value_ids.*' => 'exists:attribute_values,id',
        ]);

        $variant = DB::transaction(function () use ($product, $validated) {
            return $this->createVariantForProduct($product, $validated);
        });

        StorefrontCache::invalidate();

        return response()->json([
            'message' => 'Thêm biến thể sản phẩm thành công',
            'variant' => $variant->load('attributeValues.attribute'),
        ], 201);
    }

    public function updateVariant(Request $request, int $productId, int $variantId): JsonResponse
    {
        $variant = ProductVariant::where('product_id', $productId)->findOrFail($variantId);

        $validated = $request->validate([
            'sku' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('product_variants', 'sku')->ignore($variant->id)],
            'price' => 'sometimes|required|numeric|min:0',
            'compare_at_price' => 'nullable|numeric|min:0',
            'stock_quantity' => 'nullable|integer|min:0',
            'barcode' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
            'attribute_value_ids' => 'nullable|array',
            'attribute_value_ids.*' => 'exists:attribute_values,id',
        ]);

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
                $this->syncVariantAttributes($variant, $validated['attribute_value_ids']);
            }
        });

        StorefrontCache::invalidate();

        return response()->json([
            'message' => 'Cập nhật biến thể thành công',
            'variant' => $variant->fresh(['attributeValues.attribute']),
        ]);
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

    /**
     * Persist the variant list sent by the product edit form.
     *
     * - Existing variants are matched by id and their SKU is revalidated.
     * - A single entry without an id targets the existing default variant
     *   (simple product): only the price is synced, so the auto-generated SKU
     *   and the current stock level are preserved.
     * - Variants missing from the payload were removed in the form and are deleted.
     */
    private function syncVariantsFromPayload(Product $product, array $variantsInput): void
    {
        if ($variantsInput === []) {
            return;
        }

        $existing = $product->variants()->orderBy('id')->get()->keyBy('id');

        $targetsDefaultVariant = count($variantsInput) === 1
            && empty($variantsInput[0]['id'])
            && $existing->isNotEmpty();

        if ($targetsDefaultVariant) {
            $defaultVariant = $existing->first();

            $defaultVariant->update([
                'price' => $variantsInput[0]['price'],
                'compare_at_price' => $variantsInput[0]['compare_at_price'] ?? null,
            ]);

            $product->variants()
                ->where('id', '!=', $defaultVariant->id)
                ->delete();

            return;
        }

        $keptIds = [];

        foreach ($variantsInput as $variantData) {
            $variant = ! empty($variantData['id']) ? $existing->get((int) $variantData['id']) : null;

            if (! empty($variantData['id']) && ! $variant) {
                continue; // Stale id: the variant no longer belongs to this product.
            }

            $sku = (string) $variantData['sku'];

            Validator::make(
                ['sku' => $sku],
                ['sku' => ['required', 'string', 'max:255', Rule::unique('product_variants', 'sku')->ignore($variant?->id)]],
                ['sku.unique' => 'Mã SKU "'.$sku.'" đã tồn tại trong cửa hàng.']
            )->validate();

            if ($variant) {
                $variant->update([
                    'sku' => $sku,
                    'price' => $variantData['price'],
                    'compare_at_price' => $variantData['compare_at_price'] ?? null,
                    'stock_quantity' => $variantData['stock_quantity'] ?? 0,
                    'barcode' => $variantData['barcode'] ?? null,
                    'is_active' => $variantData['is_active'] ?? $variant->is_active,
                ]);
            } else {
                $variant = $this->createVariantForProduct($product, $variantData);
            }

            $this->syncVariantAttributes($variant, $variantData['attribute_value_ids'] ?? []);

            $keptIds[] = $variant->id;
        }

        if ($keptIds !== []) {
            $product->variants()->whereNotIn('id', $keptIds)->delete();
        }
    }

    /**
     * Keep the auto-created "-DEF" variant of a simple product aligned with base_price.
     */
    private function syncDefaultVariantPrice(Product $product, float $price): void
    {
        $variants = $product->variants()->get();

        if ($variants->count() !== 1) {
            return;
        }

        $variant = $variants->first();

        if (! Str::endsWith(Str::upper((string) $variant->sku), '-DEF')) {
            return;
        }

        $variant->update(['price' => $price]);
    }

    private function createVariantForProduct(Product $product, array $variantData): ProductVariant
    {
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => $variantData['sku'],
            'price' => $variantData['price'],
            'compare_at_price' => $variantData['compare_at_price'] ?? null,
            'stock_quantity' => $variantData['stock_quantity'] ?? 0,
            'barcode' => $variantData['barcode'] ?? null,
            'is_active' => $variantData['is_active'] ?? true,
        ]);

        if (! empty($variantData['attribute_value_ids'])) {
            $this->syncVariantAttributes($variant, $variantData['attribute_value_ids']);
        }

        return $variant;
    }

    private function syncVariantAttributes(ProductVariant $variant, array $attributeValueIds): void
    {
        $values = AttributeValue::with('attribute')->whereIn('id', $attributeValueIds)->get();

        VariantAttributeValue::where('variant_id', $variant->id)->delete();

        $optionsSummary = [];
        foreach ($values as $value) {
            VariantAttributeValue::create([
                'variant_id' => $variant->id,
                'attribute_id' => $value->attribute_id,
                'attribute_value_id' => $value->id,
            ]);

            if ($value->attribute) {
                $optionsSummary[$value->attribute->code] = $value->value;
            }
        }

        $variant->update(['options_summary' => $optionsSummary]);
    }
}
