<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An auditable exception that needs a human decision. Reconciliation rows never
 * change an order by themselves.
 */
class PaymentReconciliation extends Model
{
    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    public const DISMISSED = 'dismissed';

    protected $fillable = [
        'order_id', 'source', 'issue', 'transaction_id', 'transfer_code',
        'expected_dong', 'received_dong', 'payload', 'status',
        'assignee_id', 'reason', 'resolved_at', 'resolved_by',
    ];

    protected $casts = [
        'payload' => 'array',
        'expected_dong' => 'integer',
        'received_dong' => 'integer',
        'assignee_id' => 'integer',
        'resolved_by' => 'integer',
        'resolved_at' => 'datetime',
    ];

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::OPEN);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return HasMany<PaymentReconciliationAudit, $this>
     */
    public function audits(): HasMany
    {
        return $this->hasMany(PaymentReconciliationAudit::class, 'payment_reconciliation_id')->orderBy('id');
    }
}
