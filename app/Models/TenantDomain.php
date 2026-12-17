<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class TenantDomain extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'tenant_id',
        'domain',
        'kind',
        'status',
        'verification_token',
        'dns_checks',
        'ssl_status',
        'ssl_error',
        'verified_at',
    ];

    protected $casts = [
        'dns_checks' => 'array',
        'verified_at' => 'datetime',
    ];
}
