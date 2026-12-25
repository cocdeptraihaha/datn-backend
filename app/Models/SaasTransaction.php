<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaasTransaction extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'tenant_id',
        'platform_invoice_id',
        'subscription_id',
        'type',
        'gateway',
        'status',
        'amount',
        'currency',
        'external_id',
        'idempotency_key',
        'payload',
        'environment',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'payload' => 'array',
    ];

    /**
     * @return BelongsTo<PlatformInvoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(PlatformInvoice::class, 'platform_invoice_id');
    }
}
