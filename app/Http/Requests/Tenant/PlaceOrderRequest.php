<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class PlaceOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'session_id' => 'required|string',
            'customer_name' => 'required|string|max:255',
            'customer_phone' => 'required|string|max:32',
            'customer_email' => 'nullable|email|max:255',
            'shipping_address' => 'required|array',
            'shipping_address.address' => 'required|string',
            'shipping_address.city' => 'nullable|string',
            'shipping_address.district' => 'nullable|string',
            'shipping_address.ward' => 'nullable|string',
            'shipping_address.province_code' => 'nullable|integer',
            'shipping_address.ward_code' => 'nullable|integer',
            'payment_method' => 'required|string|in:cod,banking',
            'bank_code' => 'nullable|string',
            'notes' => 'nullable|string',
            'coupon_code' => 'nullable|string|max:64',
            'quote_token' => 'nullable|string|max:128',
        ];
    }
}
