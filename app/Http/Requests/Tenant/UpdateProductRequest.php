<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Mass-assign sau khi unset('variants') nên tập key phải khớp tuyệt đối
        // với bản gốc: thêm/bớt một rule là đổi hành vi $product->update().
        return [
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
        ];
    }
}
