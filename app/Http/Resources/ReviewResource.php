<?php

namespace App\Http\Resources;

use App\Models\Review;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Review
 */
class ReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'product_id' => $this->product_id,
            'customer_id' => $this->customer_id,
            'rating' => $this->rating,
            'comment' => $this->comment,
            'status' => $this->status,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            // Storefront chỉ eager-load customer:id,first_name,last_name.
            'customer' => $this->whenLoaded('customer', fn () => $this->customer
                ? CustomerSummaryResource::make($this->customer)
                : null),
            // Admin eager-load product:id,name.
            'product' => $this->whenLoaded('product', fn () => $this->product
                ? ['id' => $this->product->id, 'name' => $this->product->name]
                : null),
            'images' => ReviewImageResource::collection($this->whenLoaded('images')),
        ];
    }
}
