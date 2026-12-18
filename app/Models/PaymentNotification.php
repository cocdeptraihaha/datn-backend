<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PaymentNotification extends Model
{
    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    public const DISMISSED = 'dismissed';

    protected $fillable = [
        'provider', 'transaction_id', 'transfer_type', 'issue', 'tenant_id', 'order_id',
        'expected_dong', 'received_dong', 'received_account_last4', 'account_matches_shop',
        'transfer_code', 'payload', 'status',
    ];

    protected $casts = [
        'expected_dong' => 'integer',
        'received_dong' => 'integer',
        'account_matches_shop' => 'boolean',
        'payload' => 'array',
    ];

    public function getConnectionName(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }

    public function scopeUnassigned(Builder $query): Builder
    {
        return $query->whereNull('tenant_id');
    }
}
