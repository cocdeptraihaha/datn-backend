<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An auditable exception that needs a human decision. Reconciliation rows never
 * change an order by themselves.
 */
class PaymentReconciliation extends Model
{
    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    protected $fillable = [
        'order_id', 'source', 'issue', 'transaction_id', 'transfer_code',
        'expected_dong', 'received_dong', 'payload', 'status',
    ];

    protected $casts = [
        'payload' => 'array',
        'expected_dong' => 'integer',
        'received_dong' => 'integer',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
