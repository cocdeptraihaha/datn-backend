<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Api\InvoiceFormatting;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Platform\BillingService;
use App\Support\PlatformInvoiceFields;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use RuntimeException;

class SuperAdminPlatformInvoiceController extends Controller
{
    use InvoiceFormatting;

    public function __construct(private readonly BillingService $billing) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(['paid', 'pending', 'failed', 'cancelled', 'expired'])],
            'tenant_id' => ['nullable', 'string', 'max:255'],
            'invoice_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $now = now();
        $query = PlatformInvoice::query()
            ->select([
                'id',
                'tenant_id',
                'plan_id',
                'invoice_number',
                'amount',
                'refunded_amount',
                'currency',
                'environment',
                'status',
                'expires_at',
                'billing_start',
                'billing_end',
                'paid_at',
                'created_at',
            ])
            ->with(['tenant:id,data', 'plan:id,name'])
            ->orderByDesc('id');

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->whereLike('tenant_id', "%{$search}%")
                    ->orWhereHas('tenant', fn ($tq) => $tq->whereLike('data->store_name', "%{$search}%"))
                    ->orWhereLike('invoice_number', "%{$search}%");
            });
        }

        if (($validated['status'] ?? null) !== null) {
            $query->whereEffectiveStatus($validated['status'], $now);
        }

        if (($validated['tenant_id'] ?? null) !== null) {
            $query->where('tenant_id', $validated['tenant_id']);
        }

        if (($validated['invoice_id'] ?? null) !== null) {
            $query->whereKey((int) $validated['invoice_id']);
        }

        $perPage = (int) ($validated['per_page'] ?? 15);

        $invoices = $query
            ->paginate($perPage, ['*'], 'page', $validated['page'] ?? 1)
            ->withQueryString()
            ->through(function (PlatformInvoice $invoice) use ($now) {
                $storeName = trim((string) ($invoice->tenant->store_name ?? ''));

                return [
                    'id' => (int) $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'amount' => (string) $invoice->amount,
                    'status' => $invoice->effectiveStatus($now),
                    'expires_at' => $invoice->expires_at?->toIso8601String(),
                    'refunded_amount' => (string) ($invoice->refunded_amount ?? '0.00'),
                    'currency' => $invoice->currency ?: 'VND',
                    'environment' => $invoice->environment ?: 'sandbox',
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
            return $this->unconfiguredResponse($exception, 'billing_unconfigured');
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
            return $this->unconfiguredResponse($exception, 'billing_unconfigured');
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
            return $this->unconfiguredResponse($exception, 'payment_instructions_unconfigured');
        }

        return ApiResponse::item($instructions);
    }

    public function cancel(Request $request, PlatformInvoice $invoice): JsonResponse
    {
        $invoice = $this->billing->cancelInvoice($invoice, $request->user());

        return ApiResponse::entity($this->invoiceRow($invoice), 'Invoice cancelled.');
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
            return $this->unconfiguredResponse($exception, 'billing_unconfigured');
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
            ...PlatformInvoiceFields::common($invoice),
            'transaction_id' => $invoice->transaction_id,
            ...$this->invoiceCoreFields($invoice),
            'renewed_at' => $invoice->renewed_at?->toIso8601String(),
            'notes' => $invoice->notes,
            'tenant' => $this->invoiceTenantSummary($invoice, true),
            'plan' => $this->invoicePlanSummary($invoice, true),
        ];

        if ($withTransactions) {
            $row['transactions'] = $invoice->transactions->map(fn ($transaction) => $this->billing->transactionRow($transaction))->all();
            $row['reconciliation'] = $this->billing->reconcile($invoice);

            $row += PlatformInvoiceFields::payment($invoice, $this->billing);
        }

        return $row;
    }
}
