<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Announcement extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'title',
        'body',
        'audience_type',
        'audience_ids',
        'channel',
        'status',
        'scheduled_at',
        'published_at',
        'revoked_at',
        'created_by',
    ];

    protected $casts = [
        'audience_ids' => 'array',
        'scheduled_at' => 'datetime',
        'published_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    /**
     * @return HasMany<AnnouncementDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(AnnouncementDelivery::class);
    }
}
