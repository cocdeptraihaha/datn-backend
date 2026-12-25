<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AfterSaleExchangeOrder extends Model
{
    protected $fillable = [
        'exchange_number',
        'after_sale_request_id',
        'original_order_id',
        'customer_id',
        'customer_name',
        'customer_phone',
        'customer_email',
        'shipping_address',
        'items',
        'carrier',
        'tracking_number',
        'status',
        'shipped_at',
        'delivered_at',
        'created_by',
    ];

    protected $casts = [
        'shipping_address' => 'array',
        'items' => 'array',
        'customer_id' => 'integer',
        'original_order_id' => 'integer',
        'after_sale_request_id' => 'integer',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<AfterSaleRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(AfterSaleRequest::class, 'after_sale_request_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function originalOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'original_order_id');
    }
}
