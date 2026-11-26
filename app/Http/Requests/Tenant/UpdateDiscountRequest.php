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
            // Không có `sometimes`: field vắng mặt thì tự được bỏ qua, đúng như
            // hành vi cũ. `ignore($this->route('discount'))` nhận model đã bind.
            'code' => ['string', Rule::unique('discounts')->ignore($this->route('discount'))],
            'type' => [Rule::in(['percentage', 'fixed'])],
            'value' => 'numeric|min:0',
            'min_requirement' => 'nullable|numeric|min:0',
            'usage_limit' => 'nullable|integer|min:1',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ];
    }
}
