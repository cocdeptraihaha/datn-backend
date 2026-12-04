<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DiscountRedemption extends Model
{
    protected $fillable = [
        'discount_id', 'order_id', 'code', 'type', 'value', 'amount_dong',
    ];

    protected $casts = [
        'amount_dong' => 'integer',
    ];
}
