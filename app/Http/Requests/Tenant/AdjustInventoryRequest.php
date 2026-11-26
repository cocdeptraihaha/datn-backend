<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class AdjustInventoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'location_id' => 'required|integer|exists:locations,id',
            'variant_id' => 'required|integer|exists:product_variants,id',
            'qty' => 'required|integer',
            'type' => 'required|string|in:on_hand,committed',
            'reason' => 'nullable|string|max:255',
        ];
    }
}
