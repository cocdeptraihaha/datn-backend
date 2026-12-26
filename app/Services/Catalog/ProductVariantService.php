<?php

namespace App\Services\Catalog;

use App\Models\AttributeValue;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Models\VariantAttributeValue;
use App\Services\Platform\TenantEntitlementService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductVariantService
{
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
                continue;
            }

            $sku = (string) $variantData['sku'];

            Validator::make(
                ['sku' => $sku],
                ['sku' => ['required', 'string', 'max:255', Rule::unique('product_variants', 'sku')->ignore($variant?->id)]],
                ['sku.unique' => 'Mã SKU "'.$sku.'" đã tồn tại trong cửa hàng.']
            )->validate();

            $hasAttributeValueIds = array_key_exists('attribute_value_ids', $variantData)
                && is_array($variantData['attribute_value_ids']);

            if ($variant) {
                $variant->update([
                    'sku' => $sku,
                    'price' => $variantData['price'],
                    'compare_at_price' => $variantData['compare_at_price'] ?? null,
                    'stock_quantity' => $variantData['stock_quantity'] ?? 0,
                    'barcode' => $variantData['barcode'] ?? null,
                    'is_active' => $variantData['is_active'] ?? $variant->is_active,
                ]);

                if ($hasAttributeValueIds) {
                    $this->syncVariantAttributes($variant, $variantData['attribute_value_ids']);
                }
            } else {
                $variant = $this->createVariantForProduct($product, $variantData);
            }

            $keptIds[] = $variant->id;
        }

        if ($keptIds !== []) {
            $product->variants()->whereNotIn('id', $keptIds)->delete();
        }
    }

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
        // Creating a variant grows the catalog even though product count
        // does not change. Retain edits/deletions of existing variants.
        if (tenancy()->initialized) {
            $tenant = Tenant::query()->find(tenant('id'));
            if ($tenant === null) {
                throw ValidationException::withMessages(['subscription' => ['Không xác định được gói dịch vụ của cửa hàng.']]);
            }
            app(TenantEntitlementService::class)->requireActive($tenant);
        }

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
