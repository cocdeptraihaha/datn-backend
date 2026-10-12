<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationLog extends Model
{
    protected $fillable = [
        'type',
        'recipient',
        'status',
        'payload',
    ];

    protected $casts = [
        'payload' => 'array',
    ];
}
