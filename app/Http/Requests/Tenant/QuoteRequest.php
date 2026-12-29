<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class QuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'session_id' => 'required|string',
            'coupon_code' => 'nullable|string|max:64',
            'customer_email' => 'nullable|email|max:255',
            'customer_phone' => 'nullable|string|max:32',
        ];
    }
}
