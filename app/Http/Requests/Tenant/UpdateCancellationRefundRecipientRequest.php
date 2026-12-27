<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCancellationRefundRecipientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'bank_name' => ['required', 'string', 'max:120'],
            'bank_account_number' => ['required', 'string', 'regex:/^[0-9]{4,34}$/'],
            'bank_account_holder' => ['required', 'string', 'max:120'],
            'confirmed' => ['required', 'accepted'],
        ];
    }
}
