<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\UserTenant;
use App\Services\Platform\BillingService;
use App\Services\Platform\PlatformInvoicePdfService;
use App\Services\Platform\SaasBankHubService;
use App\Services\Subscription\SubscriptionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class MerchantSubscriptionInvoiceController extends Controller
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly SubscriptionManager $subscriptions,
        private readonly SaasBankHubService $saasBankHub,
        private readonly PlatformInvoicePdfService $invoicePdf,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|string|max:255',
            'status' => 'nullable|string|in:paid,pending,failed',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $tenantIds = $this->accessibleTenantIds($request->user(), (string) tenant('id'), (string) ($request->input('tenant_id') ?? ''));
        $query = PlatformInvoice::query()
            ->with(['tenant:id,data', 'plan:id,name'])
            ->whereIn('tenant_id', $tenantIds)
            ->orderByDesc('id');

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        return ApiResponse::paginated(
            $query->paginate((int) ($validated['per_page'] ?? 15), ['*'], 'page', $validated['page'] ?? 1)
                ->withQueryString()
                ->through(fn (PlatformInvoice $invoice) => $this->invoiceRow($invoice)),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|string|max:255',
            'plan_id' => [
                'required',
                'integer',
                Rule::exists('plans', 'id')->where(fn ($query) => $query->where('is_active', true)->whereNull('deleted_at')),
            ],
            'coupon_code' => 'nullable|string|max:80',
            'notes' => 'nullable|string|max:1000',
            'idempotency_key' => 'nullable|string|max:120',
            'amount' => 'prohibited',
            'expires_at' => 'prohibited',
        ]);

        $tenantId = (string) ($validated['tenant_id'] ?? tenant('id') ?? '');

        if ($tenantId === '') {
            $ownedIds = UserTenant::query()
                ->where('user_id', $request->user()->id)
                ->where('role', 'owner')
                ->pluck('tenant_id')
                ->all();

            if (count($ownedIds) === 1) {
                $tenantId = (string) $ownedIds[0];
            }
        }

        if ($tenantId === '' || ! $this->userIsOwner($request->user(), $tenantId)) {
            return response()->json(['message' => 'Forbidden: chỉ chủ cửa hàng mới được tạo hoá đơn.'], 403);
        }

        $tenant = Tenant::query()->assigned()->findOrFail($tenantId);
        $plan = Plan::query()->where('is_active', true)->findOrFail($validated['plan_id']);
        $idempotencyKey = isset($validated['idempotency_key']) ? trim((string) $validated['idempotency_key']) : null;
        $idempotencyKey = $idempotencyKey !== '' ? $idempotencyKey : null;

        if ($idempotencyKey !== null) {
            $existingInvoice = PlatformInvoice::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existingInvoice !== null) {
                if ((string) $existingInvoice->tenant_id !== (string) $tenant->id
                    || (int) $existingInvoice->plan_id !== (int) $plan->id) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => ['Idempotency key đã dùng cho hoá đơn khác.'],
                    ]);
                }

                return ApiResponse::entity(
                    $this->invoiceRow($existingInvoice->load(['tenant:id,data', 'plan:id,name'])),
                    'Invoice already exists for this idempotency key.',
                    [],
                    200,
                );
            }
        }

        $effective = $this->subscriptions->effective($tenant);
        $latest = Subscription::query()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->first();
        $sourceSubscriptionId = $latest?->id;

        if ($effective !== null && (int) $effective->plan_id === (int) $plan->id) {
            $kind = 'renewal';
            $subscriptionId = $effective->id;
            $start = $effective->ends_at !== null && $effective->ends_at->isFuture()
                ? $effective->ends_at->copy()
                : now();
        } else {
            $kind = 'plan_change';
            $subscriptionId = null;
            $start = now();
        }

        $end = $this->subscriptions->periodEnd($start, $plan->interval);

        try {
            $invoice = $this->billing->createInvoice(
                $tenant,
                $plan->id,
                (float) $plan->price,
                $validated['coupon_code'] ?? null,
                $subscriptionId,
                $validated['notes'] ?? null,
                $start->toDateString(),
                $end->toDateString(),
                $request->user(),
                null,
                $kind,
                $sourceSubscriptionId,
                $idempotencyKey,
            );
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => 'billing_unconfigured',
            ], 503);
        }

        return ApiResponse::entity(
            $this->invoiceRow($invoice->fresh(['tenant', 'plan'])),
            'Invoice created in sandbox mode.',
            [],
            201,
        );
    }

    public function show(Request $request, PlatformInvoice $invoice): JsonResponse
    {
        $this->authorizeRead($request, $invoice);

        $invoice->load(['tenant:id,data', 'plan:id,name']);
        $row = $this->invoiceRow($invoice);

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

        $row['reconciliation'] = $this->billing->reconcile($invoice);
        $row['can_simulate'] = $this->saasBankHub->canSimulate($invoice, $request->user());
        $row['can_download_pdf'] = $invoice->status === 'paid';

        return ApiResponse::item($row);
    }

    public function simulate(Request $request, PlatformInvoice $invoice): JsonResponse
    {
        $this->authorizeOwner($request, $invoice);
        abort_unless($this->saasBankHub->simulationAvailable(), 404);

        $result = $this->saasBankHub->simulate($invoice, $request->user());

        if ($result['outcome'] === 'not_payable') {
            $fresh = $result['invoice'];
            $message = match (true) {
                $fresh->status !== 'pending' => 'Chỉ hoá đơn đang chờ thanh toán mới có thể mô phỏng.',
                $fresh->expires_at === null || $fresh->expires_at->lessThanOrEqualTo(now()) => 'Hoá đơn đã hết hạn thanh toán.',
                default => 'Hoá đơn không đủ điều kiện thanh toán sandbox.',
            };

            throw ValidationException::withMessages(['invoice' => [$message]]);
        }

        if ($result['outcome'] === 'failed') {
            abort(502, ($result['state'] ?? null) === 'rejected'
                ? 'SePay Bank Hub sandbox không xử lý được yêu cầu.'
                : 'Chưa xác định được kết quả mô phỏng SePay. Vui lòng chờ IPN hoặc tra cứu trước khi thử lại.');
        }

        $fresh = $result['invoice']->load(['tenant:id,data', 'plan:id,name']);
        $row = $this->invoiceRow($fresh);
        $row['can_simulate'] = $this->saasBankHub->canSimulate($fresh, $request->user());
        $row['can_download_pdf'] = $fresh->status === 'paid';
        $row['accepted'] = true;
        $row['duplicate'] = (bool) ($result['duplicate'] ?? false);
        $row['simulation_state'] = $result['simulation_state'] ?? null;
        $row['simulation_reference'] = $result['simulation_reference'] ?? null;

        return ApiResponse::item($row, 202, ['Cache-Control' => 'no-store']);
    }

    public function pdf(Request $request, PlatformInvoice $invoice): Response|JsonResponse
    {
        $this->authorizeRead($request, $invoice);

        if ($invoice->status !== 'paid') {
            return response()->json([
                'message' => 'Hoá đơn chưa thanh toán, chưa có file PDF.',
                'code' => 'invoice_not_paid',
            ], 409);
        }

        $invoice->load(['tenant:id,data', 'plan:id,name']);

        return $this->invoicePdf->render($invoice)->download($this->invoicePdf->filename($invoice));
    }

    public function instructions(Request $request, PlatformInvoice $invoice): JsonResponse
    {
        $this->authorizeRead($request, $invoice);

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

    /**
     * @return array<int, string>
     */
    private function accessibleTenantIds($user, string $currentTenantId, string $requestedTenantId): array
    {
        $memberships = UserTenant::query()
            ->where('user_id', $user->id)
            ->whereIn('role', ['owner', 'admin'])
            ->pluck('tenant_id')
            ->all();

        if ($requestedTenantId !== '' && in_array($requestedTenantId, $memberships, true)) {
            return [$requestedTenantId];
        }

        if ($currentTenantId !== '' && in_array($currentTenantId, $memberships, true)) {
            return [$currentTenantId];
        }

        return $memberships;
    }

    private function authorizeRead(Request $request, PlatformInvoice $invoice): void
    {
        $allowed = UserTenant::query()
            ->where('user_id', $request->user()->id)
            ->where('tenant_id', $invoice->tenant_id)
            ->whereIn('role', ['owner', 'admin'])
            ->exists();

        abort_unless($allowed, 403, 'Forbidden: hoá đơn không thuộc cửa hàng của bạn.');
    }

    private function authorizeOwner(Request $request, PlatformInvoice $invoice): void
    {
        $allowed = UserTenant::query()
            ->where('user_id', $request->user()->id)
            ->where('tenant_id', $invoice->tenant_id)
            ->where('role', 'owner')
            ->exists();

        abort_unless($allowed, 403, 'Forbidden: chỉ chủ cửa hàng mới được mô phỏng thanh toán.');
    }

    private function userIsOwner($user, string $tenantId): bool
    {
        return UserTenant::query()
            ->where('user_id', $user->id)
            ->where('tenant_id', $tenantId)
            ->where('role', 'owner')
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceRow(PlatformInvoice $invoice): array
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
            'refunded_amount' => (string) $invoice->refunded_amount,
            'currency' => $invoice->currency ?: 'VND',
            'coupon_code' => $invoice->coupon_code,
            'status' => $invoice->status,
            'payment_method' => $invoice->payment_method,
            'paid_at' => $invoice->paid_at?->toIso8601String(),
            'expires_at' => $invoice->expires_at?->toIso8601String(),
            'billing_start' => $invoice->billing_start?->format('Y-m-d'),
            'billing_end' => $invoice->billing_end?->format('Y-m-d'),
            'environment' => $invoice->environment ?: 'sandbox',
            'tenant' => $invoice->tenant ? [
                'id' => $invoice->tenant->id,
                'name' => $invoice->tenant->store_name ?? $invoice->tenant->id,
            ] : null,
            'plan' => $invoice->plan ? [
                'id' => $invoice->plan->id,
                'name' => $invoice->plan->name,
            ] : null,
        ];
    }
}
