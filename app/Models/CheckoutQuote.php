<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CheckoutQuote extends Model
{
    protected $fillable = [
        'token_hash', 'session_hash', 'status', 'fingerprint', 'currency',
        'subtotal_dong', 'discount_dong', 'shipping_dong', 'tax_dong', 'grand_total_dong',
        'discount_snapshot', 'shipping_policy', 'tax_profile', 'payload', 'expires_at', 'order_id',
    ];

    protected $casts = [
        'discount_snapshot' => 'array',
        'shipping_policy' => 'array',
        'tax_profile' => 'array',
        'payload' => 'array',
        'expires_at' => 'datetime',
        'subtotal_dong' => 'integer',
        'discount_dong' => 'integer',
        'shipping_dong' => 'integer',
        'tax_dong' => 'integer',
        'grand_total_dong' => 'integer',
    ];

    /**
     * @return HasMany<CheckoutQuoteLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(CheckoutQuoteLine::class, 'quote_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isUsable(): bool
    {
        return $this->status === 'open' && $this->expires_at->isFuture();
    }
}
