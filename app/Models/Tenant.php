<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase, HasDomains;

    protected $casts = [
        'features_override' => 'array',
    ];

    public static function getCustomColumns(): array
    {
        return [
            'id',
            'status',
            'features_override',
        ];
    }

    /**
     * Chỉ các tenant đã được gán (đang hoạt động hoặc tạm ngưng).
     * Tenant pool/provisioning chưa được gán nên bị loại theo status.
     */
    public function scopeAssigned(Builder $query): Builder
    {
        return $query->whereIn('status', ['active', 'suspended']);
    }

    public function userTenants(): HasMany
    {
        return $this->hasMany(UserTenant::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_tenants', 'tenant_id', 'user_id')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class, 'tenant_id');
    }

    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class, 'tenant_id')
            ->where('status', 'active')
            ->latestOfMany();
    }
}
