<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AfterSaleRequestItem extends Model
{
    protected $fillable = [
        'after_sale_request_id',
        'order_item_id',
        'variant_id',
        'product_name',
        'variant_title',
        'sku',
        'quantity',
        'line_paid_dong',
        'replacement_variant_id',
        'replacement_snapshot',
        'received_quantity',
        'restock',
        'restocked_quantity',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'line_paid_dong' => 'integer',
        'replacement_snapshot' => 'array',
        'received_quantity' => 'integer',
        'restock' => 'boolean',
        'restocked_quantity' => 'integer',
        'variant_id' => 'integer',
        'replacement_variant_id' => 'integer',
    ];

    /**
     * @return BelongsTo<AfterSaleRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(AfterSaleRequest::class, 'after_sale_request_id');
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }
}
