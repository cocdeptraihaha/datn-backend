<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BankHubConnection extends Model
{
    protected $fillable = [
        'tenant_id', 'company_xid', 'account_xid', 'bank_bin', 'bank_name',
        'account_number', 'account_holder', 'accounts_checked_at', 'qr_status',
    ];

    protected $casts = ['accounts_checked_at' => 'datetime'];

    public function getConnectionName(): string
    {
        return config('tenancy.database.central_connection', config('database.default'));
    }
}
