<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankHubPayment extends Model
{
    protected $primaryKey = 'order_id';

    public $incrementing = false;

    protected $fillable = [
        'order_id', 'transfer_code', 'token_hash', 'account_xid', 'bank_bin',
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
}
