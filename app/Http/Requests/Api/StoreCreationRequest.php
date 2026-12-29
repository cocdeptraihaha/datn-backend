<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class StoreCreationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'store_id' => ['required', 'string', 'alpha_dash', 'min:3', 'max:100'],
            'domain' => ['required', 'string', 'min:3', 'max:63', 'regex:/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/'],
            'purchase_after_creation' => ['sometimes', 'boolean'],
            'store_name' => ['nullable', 'string', 'max:180'],
        ];
    }
}
