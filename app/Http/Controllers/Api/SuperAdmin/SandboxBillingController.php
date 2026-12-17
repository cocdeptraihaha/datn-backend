<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Platform\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SandboxBillingController extends Controller
{
    public function __construct(private readonly BillingService $billing) {}

    public function event(Request $request): JsonResponse
    {
        if ((string) config('services.sepay_saas.environment', 'sandbox') !== 'sandbox') {
            return response()->json([
                'message' => 'SaaS billing chỉ cho phép môi trường sandbox.',
                'code' => 'billing_unconfigured',
            ], 503);
        }

        $validated = $request->validate([
            'event_id' => 'required|string|max:120',
            'type' => 'required|string|max:60',
            'payload' => 'nullable|array',
        ]);

        $payload = $validated['payload'] ?? [];

        $result = $this->billing->applyGatewayEvent(
            'sepay_sandbox',
            $validated['event_id'],
            $validated['type'],
            $payload,
            $request->user(),
        );

        return ApiResponse::entity([
            'outcome' => $result['outcome'],
            'event' => [
                'id' => $result['event']->id,
                'provider' => $result['event']->provider,
                'event_id' => $result['event']->event_id,
                'type' => $result['event']->type,
                'outcome' => $result['event']->outcome,
                'processed_at' => $result['event']->processed_at?->toIso8601String(),
            ],
        ], 'Sandbox billing event processed.');
    }
}
