<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class Coupon extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'code',
        'discount_type',
        'value',
        'plan_id',
        'billing_interval',
        'max_redemptions',
        'max_redemptions_per_tenant',
        'redeemed_count',
        'starts_at',
        'expires_at',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'value' => 'decimal:2',
        'plan_id' => 'integer',
        'max_redemptions' => 'integer',
        'max_redemptions_per_tenant' => 'integer',
        'redeemed_count' => 'integer',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'is_active' => 'boolean',
    ];
}
