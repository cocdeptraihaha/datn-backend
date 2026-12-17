<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class FeatureFlag extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'key',
        'name',
        'description',
        'default_enabled',
        'is_active',
    ];

    protected $casts = [
        'default_enabled' => 'boolean',
        'is_active' => 'boolean',
    ];
}
