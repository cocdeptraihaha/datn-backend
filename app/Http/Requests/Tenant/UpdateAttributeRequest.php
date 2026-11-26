<?php

namespace App\Http\Requests\Tenant;

use App\Models\Attribute;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAttributeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Route tham số là `{attribute}` nhưng chữ ký controller dùng `int $id`,
        // nên không có implicit binding: phải tự resolve theo route param.
        $attribute = Attribute::findOrFail($this->route('attribute'));

        return [
            'name' => 'sometimes|required|string|max:255',
            'code' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('attributes', 'code')->ignore($attribute->id)],
            'type' => ['sometimes', 'required', 'string', Rule::in(['select', 'text', 'number', 'color'])],
        ];
    }
}
