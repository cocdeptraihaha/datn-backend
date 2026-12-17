<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class OwnershipTransfer extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'tenant_id',
        'from_user_id',
        'to_user_id',
        'actor_id',
        'reason',
        'impact',
        'executed_at',
    ];

    protected $casts = [
        'impact' => 'array',
        'executed_at' => 'datetime',
    ];
}
