<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'variant_id',
        'product_name',
        'variant_title',
        'sku',
        'price',
        'quantity',
        'total',
        'discount_dong',
        'line_net_dong',
        'options_snapshot',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'total' => 'decimal:2',
        'discount_dong' => 'integer',
        'line_net_dong' => 'integer',
        'options_snapshot' => 'array',
    ];

    /** @return array<string, \Closure> */
    public static function imageRelations(): array
    {
        return [
            'variant.product.images' => fn ($query) => $query->orderBy('id')->with('media:id,url,mime_type'),
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}
