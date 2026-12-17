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

        // Dạng C — payload trạng thái gói cước dựng tay.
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
            'Đã bắt đầu dùng thử miễn phí '.$this->trialDays().' ngày.',
            $this->state($request->user(), $subscription),
            201,
        );
    }

    public function subscribe(SubscriptionPlanRequest $request): JsonResponse
    {
        $subscription = $this->subscriptions->subscribe(
            $request->user(),
            $request->validated('plan_id'),
        );

        return ApiResponse::entity(
            SubscriptionResource::make($subscription),
            'Đăng ký gói cước thành công.',
            $this->state($request->user(), $subscription),
            201,
        );
    }

    /**
     * Trạng thái gói cước dùng làm payload (dạng C) và làm meta của trial/subscribe.
     */
    private function state(User $user, ?Subscription $subscription): array
    {
        return [
            'status' => $this->subscriptions->status($subscription),
            'plan' => $subscription?->plan ? PlanResource::make($subscription->plan)->resolve() : null,
            'is_trial' => $subscription?->status === SubscriptionService::TRIALING,
            'trial_ends_at' => $subscription?->trial_ends_at,
            'trial_days' => $this->trialDays(),
            'ends_at' => $subscription?->ends_at,
            'days_remaining' => $this->subscriptions->daysRemaining($subscription),
            'trial_available' => $this->subscriptions->trialAvailable($user),
            'can_create_store' => $this->subscriptions->hasAccess($user),
            'can_provision_new_store' => $this->subscriptions->canProvisionStore($user),
        ];
    }

    private function trialDays(): int
    {
        return max(1, (int) config('subscription.trial_days', 7));
    }
}
