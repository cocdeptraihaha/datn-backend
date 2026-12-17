<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class SystemAlert extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'key',
        'severity',
        'message',
        'status',
        'first_seen_at',
        'resolved_at',
        'context',
    ];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'resolved_at' => 'datetime',
        'context' => 'array',
    ];
}
