<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentReconciliationAudit extends Model
{
    protected $fillable = [
        'payment_reconciliation_id', 'actor_id', 'action', 'from_status', 'to_status',
        'from_assignee_id', 'to_assignee_id', 'reason',
    ];

    /**
     * @return BelongsTo<PaymentReconciliation, $this>
     */
    public function reconciliation(): BelongsTo
    {
        return $this->belongsTo(PaymentReconciliation::class, 'payment_reconciliation_id');
    }
}
