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
            'assignee_id' => $this->assignee_id,
            'reason' => $this->reason,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'resolved_by' => $this->resolved_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'audits' => $this->whenLoaded('audits', fn () => $this->audits->map(fn ($audit) => [
                'id' => $audit->id,
                'actor_id' => $audit->actor_id,
                'action' => $audit->action,
                'from_status' => $audit->from_status,
                'to_status' => $audit->to_status,
                'from_assignee_id' => $audit->from_assignee_id,
                'to_assignee_id' => $audit->to_assignee_id,
                'reason' => $audit->reason,
                'created_at' => $audit->created_at?->toIso8601String(),
            ])->all()),
        ];
    }
}
