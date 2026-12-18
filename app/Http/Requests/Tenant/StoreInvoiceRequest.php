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
            'order_id' => 'required|integer|min:1',
            // Legacy clients may still send these fields; totals, status and
            // the invoice number are always derived from the order server-side.
            'invoice_number' => 'nullable|string|max:64',
            'total_amount' => 'nullable|numeric',
            'vat_amount' => 'nullable|numeric',
            'status' => 'nullable|string|max:30',
        ];
    }
}
