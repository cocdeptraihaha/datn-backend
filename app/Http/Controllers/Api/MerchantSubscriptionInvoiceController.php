<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Tenant;
use App\Models\UserTenant;
use App\Services\Platform\BillingService;
use App\Services\Platform\PlatformInvoicePdfService;
use App\Services\Platform\SaasBankHubService;
use App\Services\Subscription\MerchantSubscriptionInvoiceService;
use App\Support\PlatformInvoiceFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class MerchantSubscriptionInvoiceController extends Controller
{
    use InvoiceFormatting;

    public function __construct(
        private readonly BillingService $billing,
        private readonly MerchantSubscriptionInvoiceService $invoiceCreator,
        private readonly SaasBankHubService $saasBankHub,
        private readonly PlatformInvoicePdfService $invoicePdf,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tenant_id' => 'nullable|string|max:255',
            'status' => 'nullable|string|in:paid,pending,failed,cancelled,expired,active',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $tenantIds = $this->accessibleTenantIds($request->user(), (string) tenant('id'), (string) ($request->input('tenant_id') ?? ''));
        $query = PlatformInvoice::query()
            ->with(['tenant:id,data', 'plan:id,name'])
            ->whereIn('tenant_id', $tenantIds)
            ->orderByDesc('id');

        $status = $validated['status'] ?? null;
        $now = now();

        if ($status === 'active') {
            $query->where(function ($active) use ($now) {
                $active->where('status', 'paid')
                    ->orWhere(function ($pending) use ($now) {
                        $pending->where('status', 'pending')
                            ->where(function ($notExpired) use ($now) {
                                $notExpired->whereNull('expires_at')
                                    ->orWhere('expires_at', '>', $now);
                            });
                    });
            });
        } elseif ($status === 'expired') {
            $query->where(function ($expired) use ($now) {
                $expired->where('status', 'expired')
                    ->orWhere(function ($pending) use ($now) {
                        $pending->where('status', 'pending')
                            ->whereNotNull('expires_at')
                            ->where('expires_at', '<=', $now);
                    });
            });
        } elseif ($status === 'pending') {
            $query->where('status', 'pending')
                ->where(function ($pending) use ($now) {
                    $pending->whereNull('expires_at')
                        ->orWhere('expires_at', '>', $now);
                });
        } elseif ($status !== null && $status !== '') {
            $query->where('status', $status);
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
            'renewal_subscription_id' => 'nullable|integer|min:1',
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

        if ($tenant->status === 'suspended') {
            return response()->json([
                'message' => 'Cửa hàng đang tạm dừng. '.($tenant->suspension_reason ?: 'Vui lòng liên hệ hỗ trợ.'),
                'code' => 'tenant_suspended',
                'tenant_status' => 'suspended',
                'reason' => $tenant->suspension_reason,
            ], 423);
        }

        $plan = Plan::query()->where('is_active', true)->findOrFail($validated['plan_id']);
        $idempotencyKey = isset($validated['idempotency_key']) ? trim((string) $validated['idempotency_key']) : null;
        $idempotencyKey = $idempotencyKey !== '' ? $idempotencyKey : null;

        try {
            $result = $this->invoiceCreator->create(
                $tenant,
                $plan,
                $request->user(),
                isset($validated['renewal_subscription_id']) ? (int) $validated['renewal_subscription_id'] : null,
                $validated['coupon_code'] ?? null,
                $validated['notes'] ?? null,
                $idempotencyKey,
            );
        } catch (RuntimeException $exception) {
            return $this->unconfiguredResponse($exception, 'billing_unconfigured');
        }

        $invoice = $result['invoice']->fresh(['tenant:id,data', 'plan:id,name']);

        return ApiResponse::entity(
            $this->invoiceRow($invoice),
            $result['message'],
            [],
            $result['status'],
        );
    }

    public function show(Request $request, PlatformInvoice $invoice): JsonResponse
    {
        $this->authorizeRead($request, $invoice);

        $invoice->load(['tenant:id,data', 'plan:id,name']);
        $row = $this->invoiceRow($invoice);

        $row += PlatformInvoiceFields::payment($invoice, $this->billing);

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
            return $this->unconfiguredResponse($exception, 'payment_instructions_unconfigured');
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

    private function invoiceStatus(PlatformInvoice $invoice): string
    {
        if ($invoice->status === 'pending'
            && $invoice->expires_at !== null
            && $invoice->expires_at->lessThanOrEqualTo(now())) {
            return 'expired';
        }

        return $invoice->status;
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceRow(PlatformInvoice $invoice): array
    {
        return [
            ...PlatformInvoiceFields::common($invoice),
            ...$this->invoiceCoreFields($invoice),
            'status' => $this->invoiceStatus($invoice),
            'tenant' => $this->invoiceTenantSummary($invoice),
            'plan' => $this->invoicePlanSummary($invoice),
        ];
    }
}
