<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\Platform\PlatformPermissionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $permissions = app(PlatformPermissionService::class);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'email_verified_at' => $this->email_verified_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            // Phản ánh đúng quyền hiệu lực: chỉ super admin mới true.
            'is_super_admin' => $permissions->isSuperAdmin($this->resource),
            'is_platform_user' => $permissions->isPlatformUser($this->resource),
            'platform_role' => $permissions->effectiveRole($this->resource),
            // `tenants` eager-load kèm domains; TenantResource đã xử lý phần
            // trải phẳng cột `data` và pivot nên dùng lại thay vì chép tay.
            'tenants' => TenantResource::collection($this->whenLoaded('tenants')),
        ];
    }
}
