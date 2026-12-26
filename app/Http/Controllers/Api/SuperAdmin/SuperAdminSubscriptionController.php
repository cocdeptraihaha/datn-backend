<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Exceptions\RenewalPreviewConflict;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PlatformInvoice;
use App\Models\Subscription;
use App\Services\Platform\BillingService;
use App\Services\Platform\TenantPlanResolver;
use App\Services\Subscription\SubscriptionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SuperAdminSubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionManager $subscriptions,
        private readonly BillingService $billing,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'filter' => ['sometimes', 'nullable', 'string', 'in:active,expiring,expired'],
            'plan_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'tenant_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'nullable', 'string', Rule::in(SubscriptionManager::ALLOWED_STATUSES)],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $filter = $validated['filter'] ?? null;
        $planId = $validated['plan_id'] ?? null;
        $perPage = (int) ($validated['per_page'] ?? 15);

        $now = now();
        $nowString = $now->toDateTimeString();
        $expiringUntil = $now->copy()->addDays(7)->toDateTimeString();

        $expirySql = 'CASE WHEN status = ? THEN COALESCE(trial_ends_at, ends_at) ELSE ends_at END';

        $query = Subscription::query()
            ->select(['id', 'user_id', 'tenant_id', 'plan_id', 'status', 'starts_at', 'ends_at', 'trial_ends_at', 'cancelled_at'])
            ->where(function ($scope) {
                $scope->whereNull('tenant_id')
                    ->orWhereHas('tenant', fn ($tenant) => $tenant->assigned());
            })
            ->with(['tenant:id,data', 'plan:id,name']);

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->whereLike('tenant_id', "%{$search}%")
                    ->orWhereHas('tenant', fn ($tq) => $tq->whereLike('data->store_name', "%{$search}%"))
                    ->orWhereHas('plan', fn ($pq) => $pq->whereLike('name', "%{$search}%"));
            });
        }

        if ($planId !== null) {
            $query->where('plan_id', $planId);
        }

        if (($validated['tenant_id'] ?? null) !== null) {
            $query->where('tenant_id', $validated['tenant_id']);
        }

        if (($validated['status'] ?? null) !== null) {
            $query->where('status', $validated['status']);
        }

        if (($validated['from'] ?? null) !== null) {
            $query->where('starts_at', '>=', $validated['from']);
        }

        if (($validated['to'] ?? null) !== null) {
            $query->where('starts_at', '<=', $validated['to'].' 23:59:59');
        }

        if ($filter === 'active') {
            $query->where('status', 'active')->whereRaw(
                "(($expirySql) IS NULL OR ($expirySql) > ?)",
                ['trialing', 'trialing', $nowString]
            );
        } elseif ($filter === 'expiring') {
            $query->whereIn('status', ['active', 'trialing'])->whereRaw(
                "(($expirySql) > ? AND ($expirySql) <= ?)",
                ['trialing', $nowString, 'trialing', $expiringUntil]
            );
        } elseif ($filter === 'expired') {
            $query->where(function ($expired) use ($expirySql, $nowString) {
                $expired->where('status', 'expired')
                    ->orWhere(function ($inner) use ($expirySql, $nowString) {
                        $inner->whereIn('status', ['active', 'trialing'])
                            ->whereRaw(
                                "(($expirySql) IS NOT NULL AND ($expirySql) <= ?)",
                                ['trialing', 'trialing', $nowString]
                            );
                    });
            });
        }

        if ($filter === 'expiring') {
            $query->orderByRaw("($expirySql) ASC", ['trialing'])->orderBy('id');
        } else {
            $query->orderByDesc('id');
        }

        $subscriptions = $query->paginate($perPage, ['*'], 'page', $validated['page'] ?? 1)
            ->withQueryString()
            ->through(function (Subscription $subscription) use ($now) {
                $expiresAt = $subscription->status === 'trialing'
                    ? ($subscription->trial_ends_at ?? $subscription->ends_at)
                    : $subscription->ends_at;

                $isExpiredOnDate = $expiresAt !== null && $expiresAt->lessThanOrEqualTo($now);
                $displayStatus = $subscription->status === 'expired'
                    || (in_array($subscription->status, ['active', 'trialing'], true) && $isExpiredOnDate)
                    ? 'expired'
                    : $subscription->status;

                $storeName = trim((string) ($subscription->tenant->store_name ?? ''));

                return [
                    'id' => $subscription->id,
                    'status' => $displayStatus,
                    'starts_at' => TenantPlanResolver::periodStart($subscription)?->toIso8601String(),
                    'expires_at' => $expiresAt?->toIso8601String(),
                    'tenant' => $subscription->tenant === null ? null : [
                        'id' => $subscription->tenant->id,
                        'name' => $storeName !== '' ? $storeName : (string) $subscription->tenant->id,
                    ],
                    'plan' => $subscription->plan === null ? null : [
                        'id' => $subscription->plan->id,
                        'name' => $subscription->plan->name,
                    ],
                ];
            });

        return ApiResponse::paginated($subscriptions);
    }

    public function renewPreview(Request $request, Subscription $subscription): JsonResponse
    {
        return ApiResponse::entity($this->billing->renewalPreview($subscription));
    }

    public function renew(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => 'nullable|string|max:120',
            'preview_token' => 'nullable|string|max:255',
        ]);

        try {
            $result = $this->billing->renewSubscription(
                $subscription,
                $request->user(),
                $validated['idempotency_key'] ?? null,
                $validated['preview_token'] ?? null,
            );
        } catch (RenewalPreviewConflict $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => $exception->errorCode,
            ], 409);
        } catch (\RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => 'billing_unconfigured',
            ], 503);
        }

        return ApiResponse::entity(
            [
                'subscription' => $this->subscriptions->row($result['subscription']),
                'invoice' => $this->invoiceRow($result['invoice']),
                'transaction' => $result['transaction'] ? $this->billing->transactionRow($result['transaction']) : null,
            ],
            'Subscription renewed in sandbox mode.',
        );
    }

    public function cancel(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate(['reason' => 'nullable|string|max:1000']);
        $subscription = $this->subscriptions->cancel($subscription, $request->user(), $validated['reason'] ?? null);

        return ApiResponse::entity($this->subscriptions->row($subscription), 'Subscription cancelled.');
    }

    public function expire(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate(['reason' => 'nullable|string|max:1000']);
        $subscription = $this->subscriptions->expire($subscription, $request->user(), $validated['reason'] ?? null);

        return ApiResponse::entity($this->subscriptions->row($subscription), 'Subscription expired.');
    }

    private function invoiceRow(PlatformInvoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'tenant_id' => $invoice->tenant_id,
            'plan_id' => $invoice->plan_id,
            'subscription_id' => $invoice->subscription_id,
            'amount' => (string) $invoice->amount,
            'subtotal' => $invoice->subtotal === null ? null : (string) $invoice->subtotal,
            'discount_amount' => (string) $invoice->discount_amount,
            'refunded_amount' => (string) $invoice->refunded_amount,
            'currency' => $invoice->currency,
            'status' => $invoice->status,
            'payment_method' => $invoice->payment_method,
            'paid_at' => $invoice->paid_at?->toIso8601String(),
            'environment' => $invoice->environment,
        ];
    }
}
