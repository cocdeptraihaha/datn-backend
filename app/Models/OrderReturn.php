<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderReturn extends Model
{
    protected $fillable = [
        'order_id',
        'reason',
        'status',
        'image_media_ids',
        'items',
        'idempotency_key',
    ];

    protected $casts = [
        'image_media_ids' => 'array',
        'items' => 'array',
    ];

    protected $appends = ['images'];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function getImagesAttribute(): array
    {
        $ids = $this->image_media_ids ?? [];

        if ($ids === []) {
            return [];
        }

        return Media::query()
            ->whereIn('id', $ids)
            ->get(['id', 'url', 'alt_text'])
            ->map(fn (Media $media) => [
                'id' => $media->id,
                'url' => $media->url,
                'alt_text' => $media->alt_text,
            ])
            ->values()
            ->all();
    }
}
