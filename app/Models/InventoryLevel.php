<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InventoryLevel extends Model
{
    use HasFactory;
    use HasInventoryRelations;

    public const LOW_STOCK_THRESHOLD = 10;

    protected $fillable = [
        'location_id',
        'variant_id',
        'on_hand',
        'committed',
        'available',
        'incoming',
    ];

    /**
     * Count each variant–location level, not the total quantity across locations.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeLowStock(Builder $query): Builder
    {
        return $query->where('available', '<=', self::LOW_STOCK_THRESHOLD);
    }

    protected $casts = [
        'on_hand' => 'integer',
        'committed' => 'integer',
        'available' => 'integer',
        'incoming' => 'integer',
    ];
}
