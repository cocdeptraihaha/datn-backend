<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductSpecTemplate extends Model
{
    protected $fillable = [
        'name',
        'name_key',
        'fields',
    ];

    protected function casts(): array
    {
        return [
            'fields' => 'array',
        ];
    }
}
