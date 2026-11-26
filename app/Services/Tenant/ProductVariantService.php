<?php

namespace App\Services\Tenant;

use App\Models\AttributeValue;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\VariantAttributeValue;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Biến thể sản phẩm: tạo, đồng bộ theo payload của form sửa sản phẩm, và
 * đồng bộ thuộc tính EAV.
 *
 * Tách khỏi controller để controller chỉ còn lo request/response, nhưng toàn
 * bộ hành vi (kể cả Validator::make với message tiếng Việt chạy bên trong
 * transaction) giữ nguyên như bản gốc.
 */
class ProductVariantService
{
    /**
     * Persist the variant list sent by the product edit form.
     *
     * - Existing variants are matched by id and their SKU is revalidated.
     * - A single entry without an id targets the existing default variant
     *   (simple product): only the price is synced, so the auto-generated SKU
     *   and the current stock level are preserved.
     * - Variants missing from the payload were removed in the form and are deleted.
     */
    public function syncVariantsFromPayload(Product $product, array $variantsInput): void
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
    public function syncDefaultVariantPrice(Product $product, float $price): void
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

    public function createVariantForProduct(Product $product, array $variantData): ProductVariant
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

    public function syncVariantAttributes(ProductVariant $variant, array $attributeValueIds): void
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
