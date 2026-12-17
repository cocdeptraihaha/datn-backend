<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class BackupRun extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'filename',
        'disk',
        'scope',
        'status',
        'started_at',
        'finished_at',
        'size_bytes',
        'checksum',
        'triggered_by',
        'restore_drill_at',
        'restore_duration_ms',
        'restore_report',
        'error',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'restore_drill_at' => 'datetime',
        'restore_report' => 'array',
    ];
}
