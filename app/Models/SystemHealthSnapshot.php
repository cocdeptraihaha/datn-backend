<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class SystemHealthSnapshot extends Model
{
    use UsesCentralConnection;

    public $timestamps = false;

    protected $fillable = [
        'metrics',
        'status',
        'created_at',
    ];

    protected $casts = [
        'metrics' => 'array',
        'created_at' => 'datetime',
    ];
}
