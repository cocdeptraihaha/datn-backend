<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssignProductImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Route tham số là `{id}` (không phải `{productId}`) vì chữ ký controller
        // dùng `int $productId` và không có implicit binding.
        $productId = $this->route('id');

        return [
            'media_id' => 'required|exists:media,id',
            'variant_id' => [
                'nullable',
                Rule::exists('product_variants', 'id')->where('product_id', $productId),
            ],
            'is_thumbnail' => 'nullable|boolean',
            // Giữ đúng như bản gốc: KHÔNG có min:0 ở đây (khác updateProductImage).
            'sort_order' => 'nullable|integer',
        ];
    }
}
