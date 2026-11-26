<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'category_id' => 'nullable|exists:categories,id',
            'name' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'brand' => 'nullable|string|max:255',
            'base_price' => 'nullable|numeric|min:0',
            'specs' => 'nullable|array',
            'is_active' => 'nullable|boolean',
            'variants' => 'nullable|array',
            // Bản gốc dùng `distinct` ở đây, không phải `unique` (khác storeVariant).
            'variants.*.sku' => 'required|string|max:255|distinct',
            'variants.*.price' => 'required|numeric|min:0',
            'variants.*.compare_at_price' => 'nullable|numeric|min:0',
            'variants.*.stock_quantity' => 'nullable|integer|min:0',
            'variants.*.barcode' => 'nullable|string|max:255',
            'variants.*.attribute_value_ids' => 'nullable|array',
            'variants.*.attribute_value_ids.*' => 'exists:attribute_values,id',
        ];
    }
}
