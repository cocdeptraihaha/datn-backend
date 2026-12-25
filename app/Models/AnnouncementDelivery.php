<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnnouncementDelivery extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'announcement_id',
        'tenant_id',
        'channel',
        'status',
        'sent_at',
        'error',
        'simulated',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'simulated' => 'boolean',
    ];

    /**
     * @return BelongsTo<Announcement, $this>
     */
    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }
}
