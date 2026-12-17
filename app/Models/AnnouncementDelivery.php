<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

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

    public function announcement()
    {
        return $this->belongsTo(Announcement::class);
    }
}
