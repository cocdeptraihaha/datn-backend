<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One-time code linking a root SSO session to a tenant session. Central storage.
 */
class CustomerSsoCode extends Model
{
    protected $fillable = [
        'customer_account_id',
        'tenant_id',
        'code_hash',
        'expires_at',
        'used_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('tenancy.database.central_connection', config('database.default'));
    }
}
