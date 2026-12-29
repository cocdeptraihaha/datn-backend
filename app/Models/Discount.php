<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Discount extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'code',
        'type',
        'value',
        'min_requirement',
        'usage_limit',
        'usage_limit_per_customer',
        'show_at_checkout',
        'start_date',
        'end_date',
    ];

    protected $casts = [
        'show_at_checkout' => 'boolean',
        'usage_limit_per_customer' => 'integer',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
    ];
}
