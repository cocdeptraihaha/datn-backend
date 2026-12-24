<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Tenant;
use App\Services\Subscription\SubscriptionManager;
use App\Services\Subscription\SubscriptionRenewalReminderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionManager $subscriptions,
        private readonly SubscriptionRenewalReminderService $reminders,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $tenant = Tenant::query()->find(tenant('id'));

        if ($tenant === null) {
            return response()->json(['message' => 'Tenant context missing.'], 400);
        }

        return $this->stateResponse($request, $tenant);
    }

    public function updateRenewalReminders(Request $request): JsonResponse
    {
        $tenant = Tenant::query()->find(tenant('id'));

        if ($tenant === null) {
            return response()->json(['message' => 'Tenant context missing.'], 400);
        }

        $validated = $request->validate([
            'renewal_reminders_enabled' => ['required', 'boolean'],
            'subscription_id' => ['required', 'integer', 'min:1'],
        ]);

        $this->reminders->updateRenewalReminders(
            $tenant,
            (int) $validated['subscription_id'],
            (bool) $validated['renewal_reminders_enabled'],
            $request->user(),
        );

        return $this->stateResponse($request, $tenant);
    }

    private function stateResponse(Request $request, Tenant $tenant): JsonResponse
    {
        $effective = $this->subscriptions->effective($tenant);
        $isOwner = $this->reminders->isOwner($request->user(), (string) $tenant->id);

        return ApiResponse::item([
            'subscription' => $effective ? $this->subscriptions->row($effective) : null,
            'status' => $effective?->status ?? 'none',
            'renewal_reminders_enabled' => (bool) ($effective?->renewal_reminders_enabled ?? false),
            'can_manage_renewal_reminders' => $this->reminders->canManage($effective, $request->user(), (string) $tenant->id),
            'renewal_reminder' => $isOwner && $effective !== null ? $this->reminders->reminderFor($effective) : null,
        ]);
    }
}
