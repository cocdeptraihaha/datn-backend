<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One-time email login code for the central customer identity. Central storage.
 */
class CustomerEmailOtp extends Model
{
    protected $fillable = [
        'email',
        'code_hash',
        'attempts',
        'expires_at',
        'used_at',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('tenancy.database.central_connection', config('database.default'));
    }
}
