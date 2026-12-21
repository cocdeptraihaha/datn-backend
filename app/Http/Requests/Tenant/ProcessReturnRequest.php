<?php

namespace App\Http\Requests\Tenant;

use App\Models\UserTenant;
use Illuminate\Foundation\Http\FormRequest;

class ProcessReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->input('status') !== 'restocked') {
            return true;
        }

        $membership = request()->attributes->get('tenant_membership');

        if (! $membership instanceof UserTenant) {
            return false;
        }

        $granted = $membership->effectivePermissions();

        return in_array('*', $granted, true) || in_array('returns.restock', $granted, true);
    }

    public function rules(): array
    {
        return [
            'reason' => 'required|string|max:255',
            'status' => 'nullable|in:pending,received,restocked',
            'image_media_ids' => 'sometimes|array|max:5',
            'image_media_ids.*' => 'integer|exists:media,id',
            'items' => 'required_with:idempotency_key|array|min:1',
            'items.*.order_item_id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => 'required|integer|min:1',
            'idempotency_key' => 'nullable|required_with:items|uuid',
        ];
    }
}
