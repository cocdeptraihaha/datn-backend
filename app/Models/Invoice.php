<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Invoice extends Model
{
    protected $fillable = [
        'order_id',
        'invoice_number',
        'total_amount',
        'vat_amount',
        'status',
        'kind',
        'snapshot',
        'issued_at',
        'issued_by',
        'voided_at',
        'voided_by',
        'void_reason',
    ];

    protected $casts = [
        'snapshot' => 'array',
        'issued_at' => 'datetime',
        'voided_at' => 'datetime',
        'issued_by' => 'integer',
        'voided_by' => 'integer',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
