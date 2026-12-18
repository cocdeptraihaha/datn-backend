<?php

namespace App\Http\Resources;

use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Invoice
 */
class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $snapshot = is_array($this->snapshot) ? $this->snapshot : [];
        $totals = is_array($snapshot['totals'] ?? null) ? $snapshot['totals'] : [];

        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'invoice_number' => $this->invoice_number,
            'total_amount' => $this->total_amount,
            'vat_amount' => $this->vat_amount,
            'status' => $this->status,
            'kind' => $this->kind,
            'sandbox' => (bool) ($snapshot['sandbox'] ?? false),
            'paid_amount' => (int) ($totals['paid_dong'] ?? 0),
            'outstanding_amount' => (int) ($totals['outstanding_dong'] ?? 0),
            'issued_at' => $this->issued_at?->toIso8601String(),
            'issued_by' => $this->issued_by,
            'voided_at' => $this->voided_at?->toIso8601String(),
            'voided_by' => $this->voided_by,
            'void_reason' => $this->void_reason,
            'snapshot' => $snapshot === [] ? null : $snapshot,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
