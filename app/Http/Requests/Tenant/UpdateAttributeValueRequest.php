<?php

namespace App\Http\Requests\Tenant;

use App\Models\AttributeValue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAttributeValueRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $value = AttributeValue::findOrFail((int) $this->route('valueId'));

        return [
            'value' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('attribute_values', 'value')
                    ->where('attribute_id', $value->attribute_id)
                    ->ignore($value->id),
            ],
            'label' => 'nullable|string|max:255',
            'color_code' => ['nullable', 'string', 'hex_color'],
        ];
    }
}
