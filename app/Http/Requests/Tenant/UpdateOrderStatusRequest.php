<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class UpdateOrderStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => 'sometimes|string|in:open,confirmed,completed,cancelled',
            'financial_status' => 'sometimes|string|in:pending,paid,partially_refunded,refunded',
            'fulfillment_status' => 'sometimes|string|in:unfulfilled,fulfilled,delivered',
        ];
    }
}
