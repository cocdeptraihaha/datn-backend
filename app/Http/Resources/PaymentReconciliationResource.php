<?php

namespace App\Http\Resources;

use App\Models\PaymentReconciliation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Sanitized reconciliation exception for the merchant. It never carries the
 * foreign account number or the raw transfer content.
 *
 * @mixin PaymentReconciliation
 */
class PaymentReconciliationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $payload = $this->payload ?? [];

        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'order_number' => $this->whenLoaded('order', fn () => $this->order?->order_number),
            'source' => $this->source,
            'issue' => $this->issue,
            'transaction_id' => $this->transaction_id,
            'transfer_code' => $this->transfer_code,
            'expected_dong' => $this->expected_dong,
            'received_dong' => $this->received_dong,
            'account_matches_shop' => $payload['account_matches_shop'] ?? null,
            'received_account_last4' => $payload['received_account_last4'] ?? null,
            'status' => $this->status,
            'created_at' => $this->created_at,
        ];
    }
}
