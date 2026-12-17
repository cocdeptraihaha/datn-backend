<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class PlatformLoginAttempt extends Model
{
    use UsesCentralConnection;

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'email',
        'ip',
        'user_agent',
        'outcome',
        'failure_reason',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];
}
