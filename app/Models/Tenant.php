<?php

namespace App\Models;

use App\Support\TenantDomains;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase, HasDomains;

    protected $casts = [
        'features_override' => 'array',
        'suspended_at' => 'datetime',
        'suspension_until' => 'datetime',
    ];

    public static function getCustomColumns(): array
    {
        return [
            'id',
            'status',
            'features_override',
            'suspended_at',
            'suspension_reason',
            'suspension_until',
            'suspended_by',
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

    public function statusHistories(): HasMany
    {
        return $this->hasMany(TenantStatusHistory::class, 'tenant_id')->orderByDesc('id');
    }

    public function domainRequests(): HasMany
    {
        return $this->hasMany(TenantDomain::class, 'tenant_id')->orderBy('id');
    }

    /**
     * @return Collection<int, object>
     */
    public function orderedDomains(): Collection
    {
        $domains = $this->relationLoaded('domains')
            ? $this->domains->sortBy('id')->values()
            : $this->domains()->orderBy('id')->get();

        return TenantDomains::preferredFirst($domains);
    }

    public function preferredDomain(): ?string
    {
        return TenantDomains::pickPreferred($this->orderedDomains());
    }

    public function openSupportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class, 'tenant_id');
    }
}
