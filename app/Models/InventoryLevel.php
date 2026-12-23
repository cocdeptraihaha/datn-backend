<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InventoryLevel extends Model
{
    use HasFactory;
    use HasInventoryRelations;

    protected $fillable = [
        'location_id',
        'variant_id',
        'on_hand',
        'committed',
        'available',
        'incoming',
    ];

    protected $casts = [
        'on_hand' => 'integer',
        'committed' => 'integer',
        'available' => 'integer',
        'incoming' => 'integer',
    ];
}
