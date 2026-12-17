<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class CouponRedemption extends Model
{
    use UsesCentralConnection;

    public $timestamps = false;

    protected $fillable = [
        'coupon_id',
        'tenant_id',
        'platform_invoice_id',
        'amount',
        'created_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'created_at' => 'datetime',
    ];
}
