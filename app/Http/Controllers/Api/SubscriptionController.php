<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Subscription\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function __construct(private readonly SubscriptionService $subscriptions)
    {
    }

    public function plans(): JsonResponse
    {
        return response()->json(
            Plan::query()
                ->where('is_active', true)
                ->orderBy('price')
                ->get()
        );
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $subscription = $this->subscriptions->current($user);

        return response()->json(
            $this->state($user, $subscription)
        );
    }

    public function trial(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
        ]);

        $subscription = $this->subscriptions->startTrial(
            $request->user(),
            $validated['plan_id'] ?? null,
        );

        return response()->json([
            'message' => 'Đã bắt đầu dùng thử miễn phí '.$this->trialDays().' ngày.',
            'subscription' => $subscription,
        ] + $this->state($request->user(), $subscription), 201);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['nullable', 'integer', 'exists:plans,id'],
        ]);

        $subscription = $this->subscriptions->subscribe(
            $request->user(),
            $validated['plan_id'] ?? null,
        );

        return response()->json([
            'message' => 'Đăng ký gói cước thành công.',
            'subscription' => $subscription,
        ] + $this->state($request->user(), $subscription), 201);
    }

    private function state(User $user, ?Subscription $subscription): array
    {
        return [
            'status' => $this->subscriptions->status($subscription),
            'plan' => $subscription?->plan,
            'is_trial' => $subscription?->status === SubscriptionService::TRIALING,
            'trial_ends_at' => $subscription?->trial_ends_at,
            'trial_days' => $this->trialDays(),
            'ends_at' => $subscription?->ends_at,
            'days_remaining' => $this->subscriptions->daysRemaining($subscription),
            'trial_available' => $this->subscriptions->trialAvailable($user),
            'can_create_store' => $this->subscriptions->hasAccess($user),
        ];
    }

    private function trialDays(): int
    {
        return max(1, (int) config('subscription.trial_days', 7));
    }
}
