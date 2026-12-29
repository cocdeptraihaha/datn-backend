<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderRefund extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CONFIRMED = 'confirmed';

    protected $fillable = [
        'order_id', 'return_id', 'amount_dong', 'reason', 'status', 'is_sandbox',
        'requested_by', 'approved_by', 'approved_at', 'rejected_by', 'rejected_at',
        'rejection_reason', 'confirmed_by', 'confirmed_at', 'reference', 'proof_note',
        'after_sale_request_id', 'transfer_receipt_evidence_id', 'cancellation_order_id',
        'recipient_required', 'bank_name', 'bank_account_number', 'bank_account_holder',
        'recipient_submitted_at',
    ];

    protected $hidden = [
        'recipient_link_hash',
        'recipient_email_hash',
        'recipient_link_expires_at',
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
    ];

    protected $casts = [
        'recipient_link_expires_at' => 'datetime',
        'recipient_required' => 'boolean',
        'bank_name' => 'encrypted',
        'bank_account_number' => 'encrypted',
        'bank_account_holder' => 'encrypted',
        'recipient_submitted_at' => 'datetime',
        'amount_dong' => 'integer',
        'is_sandbox' => 'boolean',
        'after_sale_request_id' => 'integer',
        'cancellation_order_id' => 'integer',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'confirmed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<OrderReturn, $this>
     */
    public function orderReturn(): BelongsTo
    {
        return $this->belongsTo(OrderReturn::class, 'return_id');
    }

    /** @return BelongsTo<AfterSaleRequest, $this> */
    public function afterSaleRequest(): BelongsTo
    {
        return $this->belongsTo(AfterSaleRequest::class, 'after_sale_request_id');
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'order_number' => $this->relationLoaded('order') ? $this->order?->order_number : null,
            'return_id' => $this->return_id,
            'after_sale_request_id' => $this->after_sale_request_id === null ? null : (int) $this->after_sale_request_id,
            'amount_dong' => $this->amount_dong,
            'reason' => $this->reason,
            'status' => $this->status,
            'is_sandbox' => $this->is_sandbox,
            ...($this->cancellation_order_id !== null || $this->after_sale_request_id !== null ? [
                'can_resend_recipient_link' => $this->cancellation_order_id !== null
                    ? $this->recipient_required && $this->status === self::PENDING && $this->recipient_submitted_at === null
                    : ($this->status === self::APPROVED && (bool) $this->getAttribute('needs_after_sale_recipient')),
            ] : []),
            'is_cancellation_refund' => $this->cancellation_order_id !== null,
            ...($this->cancellation_order_id !== null ? [
                'recipient_required' => (bool) $this->recipient_required,
                'recipient_submitted' => $this->recipient_submitted_at !== null,
            ] : []),
            'requested_by' => $this->requested_by,
            'approved_by' => $this->approved_by,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'rejected_by' => $this->rejected_by,
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'confirmed_by' => $this->confirmed_by,
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'reference' => $this->reference,
            'proof_note' => $this->proof_note,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
