<?php

namespace App\Http\Resources;

use App\Models\StaffInvitation;
use App\Support\StaffPermissionCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lời mời nhân viên. Không bao giờ trả token/hash token ra ngoài.
 *
 * @mixin StaffInvitation
 */
class StaffInvitationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $status = 'pending';

        if ($this->accepted_at !== null) {
            $status = 'accepted';
        } elseif ($this->revoked_at !== null) {
            $status = 'revoked';
        } elseif (isset($this->getAttributes()['expires_at']) && $this->expires_at->isPast()) {
            $status = 'expired';
        }

        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'email' => $this->email,
            'name' => $this->name,
            'permissions' => $this->permissions,
            'groups' => StaffPermissionCatalog::groupsForPermissions($this->permissions),
            'status' => $status,
            'expires_at' => $this->expires_at,
            'last_sent_at' => $this->last_sent_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
