<?php

namespace App\Http\Resources;

use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Tenant lưu phần lớn field trong cột JSON `data`, và Eloquent merge chúng ra
 * thành key phẳng khi serialize (ví dụ `store_name`, `theme_color`,
 * `tenancy_db_name`). Resource phải giữ đúng hành vi đó.
 *
 * Quan trọng: các key đó KHÔNG phải lúc nào cũng đến từ cột `data` (cột này có
 * thể là null trong khi attribute vẫn tồn tại). Vì vậy phải đọc từ attributes
 * thật của model thay vì suy ra từ `$tenant->data`.
 *
 * @mixin Tenant
 */
class TenantResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $tenant = $this->resource;

        // Thứ tự key phải khớp model::toArray(): các cột khai báo trong
        // getCustomColumns() đứng trước, rồi tới attribute động từ `data`.
        $out = [
            'id' => $tenant->id,
            'created_at' => $tenant->created_at,
            'updated_at' => $tenant->updated_at,
            'data' => $tenant->data,
            'status' => $tenant->status,
            'features_override' => $tenant->features_override,
        ];

        $handled = array_keys($out);

        foreach ($tenant->getAttributes() as $key => $value) {
            if (in_array($key, $handled, true)) {
                continue;
            }

            // Bỏ các quan hệ đã được render riêng bên dưới.
            if (in_array($key, ['domains', 'users', 'active_subscription', 'subscriptions', 'pivot'], true)) {
                continue;
            }

            $out[$key] = $tenant->{$key};
        }

        $out['domains'] = $this->whenLoaded('domains', fn () => $tenant->orderedDomains()->map(fn ($domain) => [
            'id' => $domain->id,
            'domain' => $domain->domain,
            'tenant_id' => $domain->tenant_id,
            'created_at' => $domain->created_at,
            'updated_at' => $domain->updated_at,
        ])->all());

        $out['users'] = $this->whenLoaded('users', fn () => $tenant->users->map(fn ($user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at,
            'created_at' => $user->created_at,
            'updated_at' => $user->updated_at,
            'is_super_admin' => (bool) $user->is_super_admin,
            'pivot' => $user->pivot ? [
                'tenant_id' => $user->pivot->tenant_id,
                'user_id' => $user->pivot->user_id,
                'role' => $user->pivot->role,
                'created_at' => $user->pivot->created_at,
                'updated_at' => $user->pivot->updated_at,
            ] : null,
        ])->all());

        $out['active_subscription'] = $this->whenLoaded('activeSubscription', fn () => $tenant->activeSubscription
            ? SubscriptionResource::make($tenant->activeSubscription)
            : null);

        $out['subscriptions'] = SubscriptionResource::collection($this->whenLoaded('subscriptions'));

        // Chỉ có khi tenant được lấy qua quan hệ belongsToMany users (superadmin
        // users list) — pivot mang role của membership.
        if ($tenant->pivot) {
            $out['pivot'] = [
                'user_id' => $tenant->pivot->user_id,
                'tenant_id' => $tenant->pivot->tenant_id,
                'role' => $tenant->pivot->role,
                'created_at' => $tenant->pivot->created_at,
                'updated_at' => $tenant->pivot->updated_at,
            ];
        }

        return $out;
    }
}
