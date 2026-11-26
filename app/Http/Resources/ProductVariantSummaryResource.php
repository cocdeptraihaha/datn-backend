<?php

namespace App\Http\Resources;

use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Bản rút gọn của ProductVariant để nhúng trong inventory level, order item...
 * Chỉ xuất các cột thật sự đã load.
 *
 * @mixin ProductVariant
 */
class ProductVariantSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $attributes = $this->resource->getAttributes();

        $allowed = [
            'id',
            'product_id',
            'sku',
            'price',
            'compare_at_price',
            'stock_quantity',
            'barcode',
            'is_active',
            'created_at',
            'updated_at',
        ];

        $out = [];

        foreach ($allowed as $key) {
            if (array_key_exists($key, $attributes)) {
                $out[$key] = $this->{$key};
            }
        }

        return $out;
    }
}
