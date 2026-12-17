<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class PlatformSetting extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'key',
        'value',
        'is_secret',
        'updated_by',
    ];

    protected $casts = [
        'value' => 'array',
        'is_secret' => 'boolean',
    ];
}
