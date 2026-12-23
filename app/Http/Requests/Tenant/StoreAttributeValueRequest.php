<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAttributeValueRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'value' => [
                'required',
                'string',
                'max:255',
                Rule::unique('attribute_values', 'value')->where('attribute_id', (int) $this->route('id')),
            ],
            'label' => 'nullable|string|max:255',
            'color_code' => ['nullable', 'string', 'hex_color'],
        ];
    }
}
