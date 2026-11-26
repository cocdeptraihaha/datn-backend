<?php

namespace App\Http\Resources;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Bản rút gọn của Customer dùng khi được nhúng trong Order.
 * `password` không bao giờ được xuất hiện.
 *
 * @mixin Customer
 */
class CustomerSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_account_id' => $this->customer_account_id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'gender' => $this->gender,
            'default_address' => $this->default_address,
            'loyalty_points' => $this->loyalty_points,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
