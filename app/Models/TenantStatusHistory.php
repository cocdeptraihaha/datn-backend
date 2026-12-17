<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class TenantStatusHistory extends Model
{
    use UsesCentralConnection;

    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'from_status',
        'to_status',
        'reason',
        'actor_id',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];
}
