<?php

namespace App\Http\Requests\SuperAdmin;

use App\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        /** @var Plan $plan */
        $plan = $this->route('plan');

        return [
            'name' => 'sometimes|required|string|max:255',
            'slug' => 'sometimes|nullable|string|max:255|unique:plans,slug,'.$plan->id,
            'price' => 'sometimes|required|numeric|min:0',
            'interval' => 'sometimes|required|string|in:month,year',
            'trial_days' => 'sometimes|nullable|integer|min:0|max:365',
            'limits' => 'nullable|array',
            'features' => 'nullable|array',
            'is_active' => 'nullable|boolean',
        ];
    }
}
