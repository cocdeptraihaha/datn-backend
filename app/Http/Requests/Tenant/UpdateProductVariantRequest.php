<?php

namespace App\Http\Requests\Tenant;

use App\Models\ProductVariant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductVariantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Route là /admin/products/{id}/variants/{variantId} — không có implicit
        // binding nên resolve tay bằng tên tham số trên route.
        $variantId = $this->route('variantId');
        $productId = $this->route('id');

        $variant = ProductVariant::where('product_id', $productId)->findOrFail($variantId);

        return [
            'sku' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('product_variants', 'sku')->ignore($variant->id)],
            'price' => 'sometimes|required|numeric|min:0',
            'compare_at_price' => 'nullable|numeric|min:0',
            'stock_quantity' => 'nullable|integer|min:0',
            'barcode' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
            'attribute_value_ids' => 'nullable|array',
            'attribute_value_ids.*' => 'exists:attribute_values,id',
        ];
    }
}
