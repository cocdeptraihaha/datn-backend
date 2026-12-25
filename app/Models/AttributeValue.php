<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttributeValue extends Model
{
    protected $fillable = [
        'attribute_id',
        'value',
        'label',
        'color_code',
    ];

    /**
     * @return BelongsTo<Attribute, $this>
     */
    public function attribute(): BelongsTo
    {
        return $this->belongsTo(Attribute::class);
    }

    public function scopeWithProductsCount(Builder $query): Builder
    {
        return $query->addSelect([
            'products_count' => VariantAttributeValue::query()
                ->join('product_variants', 'product_variants.id', '=', 'variant_attribute_values.variant_id')
                ->whereColumn('variant_attribute_values.attribute_value_id', 'attribute_values.id')
                ->selectRaw('count(distinct product_variants.product_id)'),
        ]);
    }
}
