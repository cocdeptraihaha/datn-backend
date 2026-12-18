<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\UpdateTenantStatusRequest;
use App\Http\Requests\SuperAdmin\UpdateTenantSubscriptionRequest;
use App\Http\Resources\SubscriptionResource;
use App\Http\Resources\TenantResource;
use App\Http\Responses\ApiResponse;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Tenant;
use App\Services\Platform\DomainService;
use App\Services\Platform\FeatureFlagService;
use App\Services\Platform\QuotaService;
use App\Services\Platform\TenantLifecycleService;
use App\Services\Subscription\SubscriptionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class SuperAdminTenantController extends Controller
{
    public function __construct(
        private readonly TenantLifecycleService $lifecycle,
        private readonly SubscriptionManager $subscriptions,
        private readonly DomainService $domains,
        private readonly QuotaService $quotas,
        private readonly FeatureFlagService $flags,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => 'nullable|string|max:255',
            'status' => ['nullable', 'string', Rule::in(['active', 'suspended', 'pool', 'provisioning'])],
            'locked' => 'nullable|boolean',
            'plan_id' => 'nullable|integer|min:1',
            'subscription_status' => ['nullable', 'string', Rule::in(['active', 'trialing', 'expired', 'cancelled', 'past_due', 'suspended', 'none'])],
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = Tenant::assigned()->with(['domains', 'users', 'activeSubscription.plan']);

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->whereLike('id', "%{$search}%")
                    ->orWhereHas('domains', fn ($dq) => $dq->whereLike('domain', "%{$search}%"))
                    ->orWhereHas('users', fn ($uq) => $uq->whereLike('email', "%{$search}%")->orWhereLike('name', "%{$search}%"));
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->boolean('locked')) {
            $query->where('status', 'suspended');
        }

        if ($request->filled('plan_id')) {
            $planId = (int) $request->input('plan_id');
            $query->whereHas('subscriptions', fn ($sq) => $sq->whereIn('status', ['active', 'trialing'])->where('plan_id', $planId));
        }

        if ($request->filled('subscription_status')) {
            $subStatus = $request->input('subscription_status');
            $now = now()->toDateTimeString();

            $query->whereHas('subscriptions', function ($sq) use ($subStatus, $now) {
                if ($subStatus === 'trialing') {
                    $sq->where('status', 'trialing')->where('trial_ends_at', '>', $now);
                } elseif ($subStatus === 'active') {
                    $sq->where('status', 'active')->where(fn ($inner) => $inner->whereNull('ends_at')->orWhere('ends_at', '>', $now));
                } elseif ($subStatus === 'expired') {
                    $sq->where(function ($inner) use ($now) {
                        $inner->where('status', 'expired')
                            ->orWhere(function ($exp) use ($now) {
                                $exp->whereIn('status', ['active', 'trialing'])
                                    ->whereNotNull('ends_at')
                                    ->where('ends_at', '<=', $now);
                            });
                    });
                } else {
                    $sq->where('status', $subStatus);
                }
            });
        }

        if ($request->filled('from')) {
            $query->where('created_at', '>=', $request->input('from'));
        }

        if ($request->filled('to')) {
            $query->where('created_at', '<=', $request->input('to').' 23:59:59');
        }

        return ApiResponse::paginated(
            $query->latest('created_at')->paginate($request->input('per_page', 15))
                ->through(fn (Tenant $tenant) => TenantResource::make($tenant)->resolve()),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_name' => 'required|string|max:180',
            'slug' => 'required_without:domain|nullable|string|max:80',
            'domain' => 'required_without:slug|nullable|string|max:80',
            'owner_user_id' => 'nullable|integer|exists:users,id',
            'owner_email' => 'nullable|email|max:255',
            'plan_id' => 'nullable|integer|exists:plans,id',
            'idempotency_key' => 'nullable|string|max:120',
        ]);

        if (empty($validated['owner_user_id']) && empty($validated['owner_email'])) {
            return response()->json([
                'message' => 'Cần chọn chủ sở hữu (owner_user_id hoặc owner_email).',
                'errors' => ['owner_user_id' => ['Cần chọn chủ sở hữu hợp lệ.']],
            ], 422);
        }

        $tenant = $this->lifecycle->create($validated, $request->user());
        $scheme = parse_url((string) config('app.frontend_url', 'http://localhost:3000'), PHP_URL_SCHEME) ?: 'http';

        return ApiResponse::entity(
            TenantResource::make($tenant),
            'Tenant created successfully.',
            ['store_url' => $scheme.'://'.($tenant->preferredDomain() ?? '')],
            201,
        );
    }

    public function show(string $id): JsonResponse
    {
        $tenant = Tenant::with(['domains', 'users', 'subscriptions.plan'])->findOrFail($id);

        $productCount = 0;
        $orderCount = 0;

        try {
            $tenant->run(function () use (&$productCount, &$orderCount) {
                if (Schema::hasTable('products')) {
                    $productCount = Product::count();
                }
                if (Schema::hasTable('orders')) {
                    $orderCount = Order::count();
                }
            });
        } catch (\Throwable $e) {
            // Schema might not be initialized yet
        }

        return ApiResponse::entity(TenantResource::make($tenant), null, [
            'stats' => [
                'products_count' => $productCount,
                'orders_count' => $orderCount,
            ],
            'usage' => $this->quotas->report($tenant),
            'domains' => $this->domains->listForTenant($tenant),
            'status_history' => $this->lifecycle->statusHistory($tenant),
            'subscriptions_history' => $this->subscriptions->history($tenant),
            'feature_flags' => $this->flags->tenantOverrides($tenant),
        ]);
    }

    public function updateStatus(UpdateTenantStatusRequest $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $suspensionUntil = $request->validated('suspension_until');
        $tenant = $this->lifecycle->updateStatus(
            $tenant,
            $request->validated('status'),
            $request->validated('reason'),
            $request->user(),
            $suspensionUntil ? Carbon::parse($suspensionUntil) : null,
        );

        return ApiResponse::entity(
            TenantResource::make($tenant->load(['domains', 'activeSubscription.plan'])),
            "Tenant status updated to {$tenant->status}.",
        );
    }

    public function updateSubscription(UpdateTenantSubscriptionRequest $request, string $id): JsonResponse
    {
        $validated = $request->validated();

        $tenant = Tenant::assigned()->findOrFail($id);
        $plan = Plan::findOrFail($validated['plan_id']);

        $subscription = $this->subscriptions->assign(
            $tenant,
            $plan,
            $validated['status'] ?? 'active',
            null,
            isset($validated['ends_at']) ? Carbon::parse($validated['ends_at']) : null,
            isset($validated['trial_ends_at']) ? Carbon::parse($validated['trial_ends_at']) : null,
            $validated['idempotency_key'] ?? null,
            $request->user(),
            $validated['reason'] ?? null,
        );

        return ApiResponse::entity(
            SubscriptionResource::make($subscription->load('plan')),
            'Tenant subscription updated successfully.',
            ['tenant' => TenantResource::make($tenant->fresh(['domains', 'activeSubscription.plan']))],
        );
    }

    public function subscriptions(string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);

        return ApiResponse::collection($this->subscriptions->history($tenant));
    }

    public function statusHistory(string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);

        return ApiResponse::collection($this->lifecycle->statusHistory($tenant));
    }
}
