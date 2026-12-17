<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class TenantFeatureFlagOverride extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'tenant_id',
        'feature_flag_id',
        'enabled',
        'updated_by',
    ];

    protected $casts = [
        'enabled' => 'boolean',
    ];
}
