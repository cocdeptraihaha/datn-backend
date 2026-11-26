<?php

namespace App\Http\Resources;

use App\Models\CustomerAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Danh tính khách hàng toàn cục (central DB). `password`/`remember_token`
 * nằm trong $hidden của model nhưng Resource vẫn liệt kê tường minh để
 * không bao giờ vô tình lộ ra.
 *
 * @mixin CustomerAccount
 */
class CustomerAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
