<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'email_verified_at' => $this->email_verified_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'is_super_admin' => (bool) $this->is_super_admin,
            // `tenants` eager-load kèm domains; TenantResource đã xử lý phần
            // trải phẳng cột `data` và pivot nên dùng lại thay vì chép tay.
            'tenants' => TenantResource::collection($this->whenLoaded('tenants')),
        ];
    }
}
