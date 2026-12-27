<?php

namespace App\Support;

use App\Models\PlatformInvoice;
use App\Services\Platform\BillingService;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PlatformInvoiceFields
{
    public static function common(PlatformInvoice $invoice, ?CarbonInterface $at = null): array
    {
        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'tenant_id' => $invoice->tenant_id,
            'plan_id' => $invoice->plan_id,
            'subscription_id' => $invoice->subscription_id,
            'source_subscription_id' => $invoice->source_subscription_id,
            'kind' => $invoice->kind ?? 'manual',
            'subtotal' => $invoice->subtotal === null ? null : (string) $invoice->subtotal,
            'discount_amount' => (string) $invoice->discount_amount,
            'amount' => (string) $invoice->amount,
            'refunded_amount' => (string) ($invoice->refunded_amount ?? '0.00'),
            'currency' => $invoice->currency ?: 'VND',
            'coupon_code' => $invoice->coupon_code,
            'status' => $invoice->effectiveStatus($at),
            'payment_method' => $invoice->payment_method,
        ];
    }

    public static function payment(PlatformInvoice $invoice, BillingService $billing): array
    {
        $row = [];
        if ($invoice->status === 'pending') {
            try {
                $row['payment_instructions'] = $billing->paymentInstructions($invoice);
                $row['payment_instructions_available'] = true;
            } catch (RuntimeException) {
                $row['payment_instructions'] = null;
                $row['payment_instructions_available'] = false;
                $row['payment_instructions_reason'] = 'unconfigured';
            } catch (ValidationException) {
                $row['payment_instructions'] = null;
                $row['payment_instructions_available'] = false;
                $row['payment_instructions_reason'] = 'not_payable';
            }
        }

        return $row;
    }
}
