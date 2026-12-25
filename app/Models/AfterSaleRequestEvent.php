<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AfterSaleRequestEvent extends Model
{
    protected $fillable = [
        'after_sale_request_id',
        'actor_type',
        'actor_id',
        'event_type',
        'from_status',
        'to_status',
        'note',
        'meta',
    ];

    protected $casts = [
        'actor_id' => 'integer',
        'meta' => 'array',
    ];

    /**
     * @return BelongsTo<AfterSaleRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(AfterSaleRequest::class, 'after_sale_request_id');
    }
}
