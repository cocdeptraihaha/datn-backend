<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class RecordCodCollectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount_dong' => 'nullable|integer|min:0',
            'reference' => 'nullable|string|max:120',
            'note' => 'nullable|string|max:500',
        ];
    }
}
