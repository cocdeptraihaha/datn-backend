<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class SaasGatewayEvent extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'provider',
        'event_id',
        'type',
        'platform_invoice_id',
        'payload',
        'outcome',
        'processed_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'processed_at' => 'datetime',
    ];
}
