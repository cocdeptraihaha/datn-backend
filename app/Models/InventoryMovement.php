<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InventoryMovement extends Model
{
    use HasFactory;
    use HasInventoryRelations;

    public const ACTION_TYPES = [
        'manual_adjustment',
        'order_fulfill',
        'return_restock',
        'after_sale_exchange_ship',
        'after_sale_restock',
        'backfill',
        'order_cancel_restore',
        'purchase_receive',
    ];

    protected $fillable = [
        'location_id',
        'variant_id',
        'quantity_delta',
        'balance_after',
        'action_type',
        'reference_type',
        'reference_id',
        'created_by',
    ];

    protected $casts = [
        'quantity_delta' => 'integer',
        'balance_after' => 'integer',
        'created_by' => 'integer',
    ];
}
