<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

class SystemHealthSnapshot extends Model
{
    use MassPrunable;
    use UsesCentralConnection;

    public $timestamps = false;

    protected $fillable = [
        'metrics',
        'status',
        'created_at',
    ];

    protected $casts = [
        'metrics' => 'array',
        'created_at' => 'datetime',
    ];

    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(7))->where('metrics->source', 'scheduler');
    }
}
