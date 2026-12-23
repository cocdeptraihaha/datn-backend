<?php

namespace App\Http\Controllers\Api;

use App\Models\PlatformInvoice;
use Illuminate\Http\JsonResponse;
use RuntimeException;

trait InvoiceFormatting
{
    /**
     * @return array<string, string|null>
     */
    protected function invoiceCoreFields(PlatformInvoice $invoice): array
    {
        return [
            'paid_at' => $invoice->paid_at?->toIso8601String(),
            'expires_at' => $invoice->expires_at?->toIso8601String(),
            'billing_start' => $invoice->billing_start?->format('Y-m-d'),
            'billing_end' => $invoice->billing_end?->format('Y-m-d'),
            'environment' => $invoice->environment ?: 'sandbox',
        ];
    }

    protected function invoiceTenantSummary(PlatformInvoice $invoice, bool $requireLoadedRelation = false): ?array
    {
        $tenant = $requireLoadedRelation && ! $invoice->relationLoaded('tenant') ? null : $invoice->tenant;

        return $tenant ? [
            'id' => $tenant->id,
            'name' => $tenant->store_name ?? $tenant->id,
        ] : null;
    }

    protected function invoicePlanSummary(PlatformInvoice $invoice, bool $requireLoadedRelation = false): ?array
    {
        $plan = $requireLoadedRelation && ! $invoice->relationLoaded('plan') ? null : $invoice->plan;

        return $plan ? [
            'id' => $plan->id,
            'name' => $plan->name,
        ] : null;
    }

    protected function unconfiguredResponse(RuntimeException $exception, string $code): JsonResponse
    {
        return response()->json([
            'message' => $exception->getMessage(),
            'code' => $code,
        ], 503);
    }
}
