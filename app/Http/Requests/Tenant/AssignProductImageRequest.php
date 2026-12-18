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
        $productId = $this->route('id');

        return [
            'media_id' => 'required|exists:media,id',
            'variant_id' => [
                'nullable',
                Rule::exists('product_variants', 'id')->where('product_id', $productId),
            ],
            'is_thumbnail' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
        ];
    }
}
