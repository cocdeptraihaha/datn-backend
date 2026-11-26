<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProductImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'is_thumbnail' => ['sometimes', 'boolean'],
            // Khác assignToProduct: ở đây có min:0. Giữ nguyên sự khác biệt.
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
