<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Global customer identity stored in the central database.
 * Tenant-scoped profiles live in each tenant's `customers` table.
 */
class CustomerAccount extends Authenticatable
{
    use HasApiTokens, HasFactory;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
        ];
    }

    public function getConnectionName(): ?string
    {
        return config('tenancy.database.central_connection', config('database.default'));
    }

    /**
     * Tenant profile for the currently initialized tenant, if any.
     */
    public function tenantCustomer(): ?Customer
    {
        if (! tenant('id')) {
            return null;
        }

        return Customer::where('customer_account_id', $this->id)->first();
    }
}
