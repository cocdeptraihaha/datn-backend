<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class PuckComponent extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'key',
        'name',
        'category',
        'description',
        'is_enabled',
        'is_premium',
        'required_plan_id',
    ];

    protected $casts = [
        'is_enabled' => 'boolean',
        'is_premium' => 'boolean',
    ];
}
