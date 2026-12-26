<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class ListInventoryLevelsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'location_id' => 'nullable|integer',
            'low_stock' => 'sometimes|boolean',
            'variant_id' => 'nullable|integer',
            'per_page' => 'nullable|integer|min:1|max:100',
        ];
    }
}
