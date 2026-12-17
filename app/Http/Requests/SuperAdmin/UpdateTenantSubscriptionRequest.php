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
            'status' => 'nullable|string|in:active,trialing,past_due,cancelled,suspended,expired',
            'ends_at' => 'nullable|date',
            'trial_ends_at' => 'nullable|date',
            'reason' => 'nullable|string|max:1000',
            'idempotency_key' => 'nullable|string|max:120',
        ];
    }
}
