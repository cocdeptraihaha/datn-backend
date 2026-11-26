<?php

namespace App\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'customer_id' => $this->customer_id,
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'customer_email' => $this->customer_email,
            'status' => $this->status,
            'financial_status' => $this->financial_status,
            'fulfillment_status' => $this->fulfillment_status,
            'payment_method' => $this->payment_method,
            'subtotal' => $this->subtotal,
            'discount_total' => $this->discount_total,
            'shipping_total' => $this->shipping_total,
            'grand_total' => $this->grand_total,
            'shipping_address' => $this->shipping_address,
            'notes' => $this->notes,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            // Chỉ có khi call site dùng withExists('bankHubPayment as uses_bank_hub').
            // Giữ nguyên kiểu boolean thật mà withExists sinh ra.
            'uses_bank_hub' => $this->when(
                array_key_exists('uses_bank_hub', $this->resource->getAttributes()),
                fn () => (bool) $this->uses_bank_hub,
            ),
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
            'returns' => OrderReturnResource::collection($this->whenLoaded('returns')),
            'customer' => $this->whenLoaded('customer', fn () => $this->customer
                ? CustomerSummaryResource::make($this->customer)
                : null),
        ];
    }
}
