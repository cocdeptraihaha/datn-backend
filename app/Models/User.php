<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'is_super_admin', 'platform_role', 'locked_at', 'locked_reason', 'failed_login_attempts', 'last_login_at', 'last_login_ip'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public function getConnectionName(): ?string
    {
        return config('tenancy.database.central_connection', config('database.default'));
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // Filament stays restricted to active, effective super admins until feature parity is reviewed.
        return ! $this->isLocked()
            && (bool) $this->is_super_admin
            && ($this->platform_role === null || $this->platform_role === 'super_admin');
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'locked_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function userTenants(): HasMany
    {
        return $this->hasMany(UserTenant::class);
    }

    /**
     * Gói cước của tài khoản. Mỗi tài khoản dùng một bản ghi và được tái sử
     * dụng khi dùng thử, đăng ký hoặc gia hạn.
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'user_tenants', 'user_id', 'tenant_id')
            ->withPivot('role')
            ->withTimestamps();
    }
}
