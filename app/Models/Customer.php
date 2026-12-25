<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class Customer extends Authenticatable
{
    use HasApiTokens, HasFactory;

    protected $fillable = [
        'customer_account_id',
        'name',
        'email',
        'phone',
        'password',
        'gender',
        'default_address',
        'address_book',
        'loyalty_points',
    ];

    protected $hidden = [
        'password',
    ];

    protected $casts = [
        'default_address' => 'array',
        'address_book' => 'array',
        'password' => 'hashed',
    ];

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
