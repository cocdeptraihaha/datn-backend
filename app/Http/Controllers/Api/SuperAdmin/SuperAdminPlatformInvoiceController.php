<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Platform\BillingService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SuperAdminPlatformInvoiceController extends Controller
{
    public function __construct(private readonly BillingService $billing) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(['paid', 'pending', 'failed'])],
            'tenant_id' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = PlatformInvoice::query()
            ->select([
                'id',
                'tenant_id',
                'plan_id',
                'invoice_number',
                'amount',
                'status',
                'billing_start',
                'billing_end',
                'paid_at',
                'created_at',
            ])
            ->with(['tenant:id,data', 'plan:id,name'])
            ->orderByDesc('id');

        if (($validated['status'] ?? null) !== null) {
            $query->where('status', $validated['status']);
        }

        if (($validated['tenant_id'] ?? null) !== null) {
            $query->where('tenant_id', $validated['tenant_id']);
        }

        $perPage = (int) ($validated['per_page'] ?? 15);

        $invoices = $query
            ->paginate($perPage, ['*'], 'page', $validated['page'] ?? 1)
            ->withQueryString()
            ->through(function (PlatformInvoice $invoice) {
                $storeName = trim((string) ($invoice->tenant?->store_name ?? ''));

                return [
                    'id' => (int) $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'amount' => (string) $invoice->amount,
                    'status' => $invoice->status,
                    'billing_start' => $invoice->billing_start?->format('Y-m-d'),
                    'billing_end' => $invoice->billing_end?->format('Y-m-d'),
                    'paid_at' => $invoice->paid_at?->toIso8601String(),
                    'created_at' => $invoice->created_at?->toIso8601String(),
                    'tenant' => $invoice->tenant === null ? null : [
                        'id' => (string) $invoice->tenant->id,
                        'name' => $storeName !== '' ? $storeName : (string) $invoice->tenant->id,
                    ],
                    'plan' => $invoice->plan === null ? null : [
                        'id' => (int) $invoice->plan->id,
                        'name' => $invoice->plan->name,
                    ],
                ];
            });

        return ApiResponse::paginated($invoices);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'required|string|exists:tenants,id',
            'plan_id' => 'nullable|integer|exists:plans,id',
            'amount' => 'nullable|numeric|min:0',
            'coupon_code' => 'nullable|string|max:80',
            'subscription_id' => 'nullable|integer|exists:subscriptions,id',
            'notes' => 'nullable|string|max:1000',
            'billing_start' => 'nullable|date',
            'billing_end' => 'nullable|date|after_or_equal:billing_start',
            'expires_at' => 'nullable|date|after:now',
            'idempotency_key' => 'nullable|string|max:120',
        ]);

        $tenant = Tenant::query()->assigned()->findOrFail($validated['tenant_id']);

        if (isset($validated['subscription_id'])) {
            $subscription = Subscription::query()->where('tenant_id', $tenant->id)->findOrFail($validated['subscription_id']);
            $validated['subscription_id'] = $subscription->id;
        }

        try {
            $invoice = $this->billing->createInvoice(
                $tenant,
                $validated['plan_id'] ?? null,
                isset($validated['amount']) ? (float) $validated['amount'] : null,
                $validated['coupon_code'] ?? null,
                $validated['subscription_id'] ?? null,
                $validated['notes'] ?? null,
                $validated['billing_start'] ?? null,
                $validated['billing_end'] ?? null,
                $request->user(),
                isset($validated['expires_at']) ? Carbon::parse($validated['expires_at']) : null,
                'manual',
                null,
                $validated['idempotency_key'] ?? null,
            );
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => 'billing_unconfigured',
            ], 503);
        }

        return ApiResponse::entity($this->invoiceRow($invoice), 'Invoice created in sandbox mode.', [], 201);
    }

    public function show(PlatformInvoice $invoice): JsonResponse
    {
        $invoice->load(['tenant', 'plan', 'transactions']);

        return ApiResponse::item($this->invoiceRow($invoice, true));
    }

    public function pdf(PlatformInvoice $invoice)
    {
        $invoice->load(['tenant.domains', 'plan']);

        $pdf = Pdf::loadView('pdf.platform-invoice', ['invoice' => $invoice]);

        return $pdf->download("invoice-{$invoice->invoice_number}.pdf");
    }

    public function pay(Request $request, PlatformInvoice $invoice): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => 'nullable|string|max:120',
            'amount' => 'nullable|numeric|min:0',
            'reference' => 'nullable|string|max:120',
            'environment' => 'nullable|string|max:30',
        ]);

        $payload = [
            'amount' => $validated['amount'] ?? (string) $invoice->amount,
            'reference' => $validated['reference'] ?? (string) $invoice->invoice_number,
            'environment' => $validated['environment'] ?? 'sandbox',
        ];

        try {
            $result = $this->billing->payInvoiceSandbox(
                $invoice,
                $request->user(),
                $validated['idempotency_key'] ?? null,
                $payload,
            );
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => 'billing_unconfigured',
            ], 503);
        }

        return ApiResponse::entity([
            'invoice' => $this->invoiceRow($result['invoice']),
            'transaction' => $result['transaction'] ? $this->billing->transactionRow($result['transaction']) : null,
            'already_paid' => $result['transaction'] === null,
        ], 'Invoice paid in sandbox mode.');
    }

    public function paymentInstructions(PlatformInvoice $invoice): JsonResponse
    {
        try {
            $instructions = $this->billing->paymentInstructions($invoice);
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => 'payment_instructions_unconfigured',
            ], 503);
        }

        return ApiResponse::item($instructions);
    }

    public function refund(Request $request, PlatformInvoice $invoice): JsonResponse
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'reason' => 'nullable|string|max:500',
            'idempotency_key' => 'nullable|string|max:120',
        ]);

        try {
            $result = $this->billing->refundInvoice(
                $invoice,
                (float) $validated['amount'],
                $request->user(),
                $validated['reason'] ?? null,
                $validated['idempotency_key'] ?? null,
            );
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => 'billing_unconfigured',
            ], 503);
        }

        return ApiResponse::entity([
            'invoice' => $this->invoiceRow($result['invoice']),
            'transaction' => $result['transaction'] ? $this->billing->transactionRow($result['transaction']) : null,
        ], 'Refund recorded in sandbox mode.');
    }

    public function reconcile(PlatformInvoice $invoice): JsonResponse
    {
        return ApiResponse::item($this->billing->reconcile($invoice));
    }

    private function invoiceRow(PlatformInvoice $invoice, bool $withTransactions = false): array
    {
        $row = [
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
            'refunded_amount' => (string) $invoice->refunded_amount,
            'currency' => $invoice->currency ?: 'VND',
            'coupon_code' => $invoice->coupon_code,
            'status' => $invoice->status,
            'payment_method' => $invoice->payment_method,
            'transaction_id' => $invoice->transaction_id,
            'paid_at' => $invoice->paid_at?->toIso8601String(),
            'expires_at' => $invoice->expires_at?->toIso8601String(),
            'billing_start' => $invoice->billing_start?->format('Y-m-d'),
            'billing_end' => $invoice->billing_end?->format('Y-m-d'),
            'environment' => $invoice->environment ?: 'sandbox',
            'renewed_at' => $invoice->renewed_at?->toIso8601String(),
            'notes' => $invoice->notes,
            'tenant' => $invoice->relationLoaded('tenant') && $invoice->tenant ? [
                'id' => $invoice->tenant->id,
                'name' => $invoice->tenant->store_name ?? $invoice->tenant->id,
            ] : null,
            'plan' => $invoice->relationLoaded('plan') && $invoice->plan ? [
                'id' => $invoice->plan->id,
                'name' => $invoice->plan->name,
            ] : null,
        ];

        if ($withTransactions) {
            $row['transactions'] = $invoice->transactions->map(fn ($transaction) => $this->billing->transactionRow($transaction))->all();
            $row['reconciliation'] = $this->billing->reconcile($invoice);

            if ($invoice->status === 'pending') {
                try {
                    $row['payment_instructions'] = $this->billing->paymentInstructions($invoice);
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
        }

        return $row;
    }
}
