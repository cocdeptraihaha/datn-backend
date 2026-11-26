<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCustomerAddressesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'address' => 'required|array',
            'address.street' => 'required|string',
            'address.city' => 'required|string',
            'address.district' => 'nullable|string',
            'address.ward' => 'required|string',
            'address.province_code' => 'nullable|integer',
            'address.ward_code' => 'nullable|integer',
        ];
    }
}
