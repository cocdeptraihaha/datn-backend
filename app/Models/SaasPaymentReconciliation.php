<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class SaasPaymentReconciliation extends Model
{
    use UsesCentralConnection;

    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    protected $fillable = [
        'platform_invoice_id',
        'tenant_id',
        'provider',
        'event_id',
        'invoice_reference',
        'issue',
        'expected_amount',
        'received_amount',
        'payload',
        'status',
        'resolved_at',
    ];

    protected $casts = [
        'expected_amount' => 'decimal:2',
        'received_amount' => 'decimal:2',
        'payload' => 'array',
        'resolved_at' => 'datetime',
    ];
}
