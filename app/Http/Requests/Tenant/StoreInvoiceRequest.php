<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class StoreInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'order_id' => 'required|integer',
            'invoice_number' => 'required|string|unique:invoices',
            'total_amount' => 'required|numeric',
            'vat_amount' => 'nullable|numeric',
            'status' => 'nullable|string',
        ];
    }
}
