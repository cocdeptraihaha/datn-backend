<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class TenantResourceOverride extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'tenant_id',
        'limits',
        'updated_by',
        'reason',
    ];

    protected $casts = [
        'limits' => 'array',
    ];
}
