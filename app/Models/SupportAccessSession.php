<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class SupportAccessSession extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'platform_user_id',
        'tenant_id',
        'reason',
        'read_only',
        'expires_at',
        'revoked_at',
        'ended_at',
        'ip',
        'user_agent',
        'actions_count',
    ];

    protected $casts = [
        'read_only' => 'boolean',
        'expires_at' => 'datetime',
        'revoked_at' => 'datetime',
        'ended_at' => 'datetime',
        'actions_count' => 'integer',
    ];

    public function isActive(): bool
    {
        return $this->revoked_at === null
            && $this->ended_at === null
            && $this->expires_at->isFuture();
    }
}
