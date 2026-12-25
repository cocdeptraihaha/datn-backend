<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserTenant extends Model
{
    public function getConnectionName()
    {
        return config('tenancy.database.central_connection', config('database.default'));
    }

    protected $fillable = [
        'user_id',
        'tenant_id',
        'role',
        'permissions',
    ];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
        ];
    }

    /**
     * Nguồn duy nhất cho quyền hiệu lực của một membership.
     *
     * - owner/admin vẫn nhận wildcard từ config, không phụ thuộc cột permissions.
     * - staff có permissions NULL giữ hành vi cũ (theo allowlist role).
     * - staff có mảng tường minh (kể cả rỗng) dùng đúng mảng đó, không fallback.
     *
     * @return array<int, string>
     */
    public function effectivePermissions(): array
    {
        $rolePermissions = (array) config('tenant_permissions.'.$this->role, []);

        if (in_array('*', $rolePermissions, true)) {
            return $rolePermissions;
        }

        if ($this->permissions !== null) {
            return array_values(array_unique(array_map('strval', (array) $this->permissions)));
        }

        return $rolePermissions;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
