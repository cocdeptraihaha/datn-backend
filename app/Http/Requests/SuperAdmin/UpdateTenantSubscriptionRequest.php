<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTenantSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'plan_id' => 'required|exists:plans,id',
            'status' => 'nullable|string|in:active,trialing,past_due,cancelled,suspended',
            'ends_at' => 'nullable|date',
        ];
    }
}
