<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentEvent extends Model
{
    public const CUSTOMER_COLLECTED = 'cod_customer_collected';

    public const MERCHANT_REMITTED = 'cod_merchant_remitted';

    public const BANK_IPN_MATCHED = 'bank_ipn_matched';

    protected $fillable = [
        'order_id', 'event_type', 'actor_type', 'actor_id', 'amount_dong', 'is_sandbox',
        'evidence_type', 'evidence_reference', 'note', 'meta', 'occurred_at',
    ];

    protected $casts = [
        'amount_dong' => 'integer',
        'is_sandbox' => 'boolean',
        'meta' => 'array',
        'occurred_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
