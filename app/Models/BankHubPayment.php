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
        'simulation_requested_at',
    ];

    protected $casts = [
        'amount_vnd' => 'integer',
        'paid_at' => 'datetime',
        'simulation_requested_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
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
