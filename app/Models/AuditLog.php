<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class AuditLog extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'actor_id',
        'actor_email',
        'actor_role',
        'action',
        'target_type',
        'target_id',
        'reason',
        'status',
        'ip',
        'user_agent',
        'changes',
        'metadata',
    ];

    protected $casts = [
        'changes' => 'array',
        'metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit logs are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit logs are append-only.'));
    }
}
