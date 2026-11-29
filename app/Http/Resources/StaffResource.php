<?php

namespace App\Http\Resources;

use App\Models\UserTenant;
use App\Support\StaffPermissionCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Membership của một user trong tenant hiện tại.
 * `user` chỉ xuất hiện khi call site đã eager-load (index/store đều làm vậy).
 *
 * @mixin UserTenant
 */
class StaffResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'tenant_id' => $this->tenant_id,
            'role' => $this->role,
            // NULL = membership cũ dùng quyền theo role; mảng = phạm vi tường minh.
            'permissions' => $this->permissions,
            'groups' => StaffPermissionCatalog::groupsForPermissions($this->permissions),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'user' => $this->whenLoaded('user', fn () => $this->user
                ? [
                    'id' => $this->user->id,
                    'name' => $this->user->name,
                    'email' => $this->user->email,
                    'is_super_admin' => (bool) $this->user->is_super_admin,
                ]
                : null),
        ];
    }
}
