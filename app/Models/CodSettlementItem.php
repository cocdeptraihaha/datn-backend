<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CodSettlementItem extends Model
{
    protected $fillable = [
        'cod_settlement_id', 'order_id', 'expected_dong', 'matched_dong',
        'difference_dong', 'status',
    ];

    protected $casts = [
        'expected_dong' => 'integer',
        'matched_dong' => 'integer',
        'difference_dong' => 'integer',
    ];

    /**
     * @return BelongsTo<CodSettlement, $this>
     */
    public function settlement(): BelongsTo
    {
        return $this->belongsTo(CodSettlement::class, 'cod_settlement_id');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'order_number' => $this->relationLoaded('order') ? $this->order?->order_number : null,
            'expected_dong' => $this->expected_dong,
            'matched_dong' => $this->matched_dong,
            'difference_dong' => $this->difference_dong,
            'status' => $this->status,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
