<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankHubPayment extends Model
{
    protected $primaryKey = 'order_id';

    public $incrementing = false;

    protected $fillable = [
        'order_id', 'transfer_code', 'token_hash', 'token_nonce', 'account_xid', 'bank_bin',
        'bank_name', 'account_number', 'account_holder', 'amount_vnd', 'transaction_id', 'paid_at',
        'simulation_requested_at', 'simulation_state', 'simulation_reference', 'expires_at',
    ];

    protected $casts = [
        'amount_vnd' => 'integer',
        'paid_at' => 'datetime',
        'simulation_requested_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (BankHubPayment $payment): void {
            if ($payment->expires_at !== null) {
                return;
            }

            $order = Order::query()->find($payment->order_id);

            if ($order === null
                || $order->payment_method !== 'banking'
                || $order->status === 'cancelled'
                || $order->financial_status !== 'pending') {
                return;
            }

            $minutes = max(1, (int) config('payment_expiry.bank_hub_ttl_minutes', 15));

            $payment->expires_at = now()->addMinutes($minutes);
        });
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Keep the immutable reference used by IPN routing, but apply the bank's
     * required description to the actual QR, displayed copy text and simulation.
     */
    public function transferContent(): string
    {
        return ($this->bank_bin === '970415' ? 'SEVQR ' : '').$this->transfer_code;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function simulationState(): ?string
    {
        if ($this->simulation_state !== null) {
            return $this->simulation_state;
        }

        return $this->simulation_requested_at !== null ? 'uncertain' : null;
    }

    /**
     * Derive the raw checkout token from its stored nonce.
     *
     * The raw token is never persisted, only its lookup hash, so replaying an
     * idempotent checkout can return the same token again without the database
     * exposing a usable secret. Returns null for rows from before the nonce
     * column existed.
     */
    public function deriveRawToken(): ?string
    {
        if ($this->token_nonce === null || $this->token_nonce === '') {
            return null;
        }

        return hash_hmac('sha256', $this->token_nonce, (string) config('app.key'));
    }
}
