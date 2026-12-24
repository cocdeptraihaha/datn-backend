<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiSetting extends Model
{
    protected $fillable = [
        'storefront',
        'merchant',
        'products',
        'inventory',
        'orders',
        'revenue',
        'promotions',
        'descriptions',
        'promotion_ideas',
        'layout_create',
        'layout_reorder',
        'layout_colors',
        'layout_copy',
    ];

    protected $casts = [
        'storefront' => 'boolean',
        'merchant' => 'boolean',
        'products' => 'boolean',
        'inventory' => 'boolean',
        'orders' => 'boolean',
        'revenue' => 'boolean',
        'promotions' => 'boolean',
        'descriptions' => 'boolean',
        'promotion_ideas' => 'boolean',
        'layout_create' => 'boolean',
        'layout_reorder' => 'boolean',
        'layout_colors' => 'boolean',
        'layout_copy' => 'boolean',
    ];
}
