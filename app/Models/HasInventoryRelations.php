<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait HasInventoryRelations
{
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }
}
