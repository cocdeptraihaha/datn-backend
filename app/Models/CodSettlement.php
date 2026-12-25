<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CodSettlement extends Model
{
    public const MATCHED = 'matched';

    public const DISCREPANCY = 'discrepancy';

    protected $fillable = [
        'reference', 'note', 'expected_dong', 'received_dong', 'difference_dong',
        'status', 'actor_id',
    ];

    protected $casts = [
        'expected_dong' => 'integer',
        'received_dong' => 'integer',
        'difference_dong' => 'integer',
    ];

    /**
     * @return HasMany<CodSettlementItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(CodSettlementItem::class);
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'reference' => $this->reference,
            'note' => $this->note,
            'received_dong' => $this->received_dong,
            'expected_dong' => $this->expected_dong,
            'difference_dong' => $this->difference_dong,
            'actor_id' => $this->actor_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'items' => $this->relationLoaded('items')
                ? $this->items->map(fn (CodSettlementItem $item) => $item->toApiArray())->all()
                : [],
        ];
    }
}
