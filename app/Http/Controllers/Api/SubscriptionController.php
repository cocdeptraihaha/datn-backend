<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SubscriptionPlanRequest;
use App\Http\Resources\PlanResource;
use App\Http\Resources\SubscriptionResource;
use App\Http\Responses\ApiResponse;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Subscription\SubscriptionService;
use App\Support\TenantStoreUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function __construct(private readonly SubscriptionService $subscriptions) {}

    public function plans(): JsonResponse
    {
        return ApiResponse::collection(
            PlanResource::collection(
                Plan::query()
                    ->where('is_active', true)
                    ->orderBy('price')
                    ->get()
            )->resolve(),
        );
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $subscription = $this->subscriptions->current($user);

        return ApiResponse::item($this->state($user, $subscription));
    }

    public function trial(SubscriptionPlanRequest $request): JsonResponse
    {
        $subscription = $this->subscriptions->startTrial(
            $request->user(),
            $request->validated('plan_id'),
        );

        return ApiResponse::entity(
            SubscriptionResource::make($subscription),
            'Đã bắt đầu dùng thử miễn phí '.$this->trialDays($subscription->plan).' ngày.',
            $this->state($request->user(), $subscription),
            201,
        );
    }

    public function subscribe(): JsonResponse
    {
        return response()->json([
            'message' => 'Không thể mua gói trả phí trước khi tạo cửa hàng. Hãy bắt đầu dùng thử miễn phí để tạo cửa hàng, sau đó mua hoặc gia hạn gói qua hoá đơn đăng ký trong trang quản trị.',
            'code' => 'subscription_requires_store',
        ], 422);
    }

    private function state(User $user, ?Subscription $subscription): array
    {
        $trialPlan = $this->subscriptions->defaultPlan();
        $pendingStore = $this->subscriptions->pendingStore($user);

        return [
            'status' => $this->subscriptions->status($subscription),
            'plan' => $subscription?->plan ? PlanResource::make($subscription->plan)->resolve() : null,
            'is_trial' => $subscription?->status === SubscriptionService::TRIALING,
            'trial_ends_at' => $subscription?->trial_ends_at,
            'trial_plan' => $trialPlan ? PlanResource::make($trialPlan)->resolve() : null,
            'trial_days' => $this->trialDays($subscription->plan ?? $trialPlan),
            'ends_at' => $subscription?->ends_at,
            'days_remaining' => $this->subscriptions->daysRemaining($subscription),
            'trial_available' => $this->subscriptions->trialAvailable($user),
            'can_create_store' => $this->subscriptions->hasAccess($user),
            'can_provision_new_store' => $this->subscriptions->canProvisionStore($user),
            'can_create_unpaid_store' => $this->subscriptions->canCreateUnpaidStore($user),
            'pending_store' => $pendingStore ? [
                'id' => (string) $pendingStore->id,
                'name' => (string) $pendingStore->store_name,
                'url' => TenantStoreUrl::forTenant($pendingStore),
            ] : null,
        ];
    }

    private function trialDays(?Plan $plan = null): int
    {
        return ($plan->trial_days ?? 0) > 0 ? (int) $plan->trial_days : max(1, (int) config('subscription.trial_days', 7));
    }
}
