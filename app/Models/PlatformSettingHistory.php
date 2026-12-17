<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class PlatformSettingHistory extends Model
{
    use UsesCentralConnection;

    public $timestamps = false;

    protected $fillable = [
        'key',
        'old_value',
        'new_value',
        'is_secret',
        'actor_id',
        'reason',
        'created_at',
    ];

    protected $casts = [
        'old_value' => 'array',
        'new_value' => 'array',
        'is_secret' => 'boolean',
        'created_at' => 'datetime',
    ];
}
