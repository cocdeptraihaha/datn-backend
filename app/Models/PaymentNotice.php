<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentNotice extends Model
{
    public const RECIPIENT_CUSTOMER = 'customer';

    public const RECIPIENT_SHOP = 'shop';

    public const EVENT_PAID = 'paid';

    public const EVENT_REFUNDED = 'refunded';

    protected $fillable = [
        'order_id',
        'order_number',
        'customer_id',
        'recipient_type',
        'event',
        'reference',
        'amount_dong',
        'title',
        'message',
        'read_at',
        'dedupe_key',
    ];

    protected $casts = [
        'customer_id' => 'integer',
        'amount_dong' => 'integer',
        'read_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
