<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Tenant;
use App\Services\Subscription\SubscriptionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantSubscriptionController extends Controller
{
    public function __construct(private readonly SubscriptionManager $subscriptions) {}

    public function show(Request $request): JsonResponse
    {
        $tenant = Tenant::query()->find(tenant('id'));

        if ($tenant === null) {
            return response()->json(['message' => 'Tenant context missing.'], 400);
        }

        $effective = $this->subscriptions->effective($tenant);

        return ApiResponse::item([
            'subscription' => $effective ? $this->subscriptions->row($effective) : null,
            'status' => $effective?->status ?? 'none',
        ]);
    }
}
