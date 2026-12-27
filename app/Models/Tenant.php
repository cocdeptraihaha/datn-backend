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
use Stancl\Tenancy\Database\Models\Domain;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

/**
 * @property int|null $logo_media_id Raster image in the tenant media library.
 * @property string|null $logo_url URL resolved from the selected media (not user-submitted).
 * @property string|null $store_name Tenant display name stored in the virtual data column.
 */
class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase, HasDomains {
        HasDomains::domains as private traitDomains;
    }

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
     * @param  Builder<Tenant>  $query
     * @return Builder<Tenant>
     */
    public function scopeAssigned(Builder $query): Builder
    {
        return $query->whereIn('status', ['active', 'suspended']);
    }

    /**
     * @return HasMany<Domain, $this>
     */
    public function domains(): HasMany
    {
        return $this->traitDomains();
    }

    /**
     * @return HasMany<UserTenant, $this>
     */
    public function userTenants(): HasMany
    {
        return $this->hasMany(UserTenant::class);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_tenants', 'tenant_id', 'user_id')
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * @return HasMany<Subscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class, 'tenant_id');
    }

    /**
     * @return HasOne<Subscription, $this>
     */
    public function activeSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class, 'tenant_id')
            ->where('status', 'active')
            ->latestOfMany();
    }

    /**
     * @return HasMany<TenantStatusHistory, $this>
     */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(TenantStatusHistory::class, 'tenant_id')->orderByDesc('id');
    }

    /**
     * @return HasMany<TenantDomain, $this>
     */
    public function domainRequests(): HasMany
    {
        return $this->hasMany(TenantDomain::class, 'tenant_id')->orderBy('id');
    }

    /**
     * @return Collection<int, covariant \Stancl\Tenancy\Contracts\Domain>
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

    /**
     * @return HasMany<SupportTicket, $this>
     */
    public function openSupportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class, 'tenant_id');
    }
}
