<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTenantStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => 'required|string|in:active,suspended',
            'reason' => 'nullable|string|max:1000',
            'suspension_until' => 'nullable|date|after:now',
        ];
    }
}
