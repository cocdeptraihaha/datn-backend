<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDiscountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['string', Rule::unique('discounts')->ignore($this->route('discount'))],
            'type' => [Rule::in(['percentage', 'fixed'])],
            'value' => 'numeric|min:0',
            'min_requirement' => 'nullable|numeric|min:0',
            'show_at_checkout' => 'sometimes|boolean',
            'usage_limit' => 'nullable|integer|min:1',
            'usage_limit_per_customer' => 'nullable|integer|min:1|max:2147483647',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ];
    }
}
