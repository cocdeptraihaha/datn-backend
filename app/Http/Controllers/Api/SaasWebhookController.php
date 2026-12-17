<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Platform\BillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SaasWebhookController extends Controller
{
    public function __invoke(Request $request, BillingService $billing): JsonResponse
    {
        $secret = (string) config('services.sepay_saas.webhook_secret');

        if ($secret === '') {
            return response()->json([
                'message' => 'SePay SaaS webhook secret is not configured.',
                'code' => 'webhook_not_configured',
            ], 503);
        }

        if ((string) config('services.sepay_saas.environment', 'sandbox') !== 'sandbox') {
            return response()->json([
                'message' => 'SaaS billing chỉ cho phép môi trường sandbox.',
                'code' => 'billing_unconfigured',
            ], 503);
        }

        $raw = $request->getContent();
        $signature = (string) $request->header('X-SePay-Signature');
        $expected = hash_hmac('sha256', $raw, $secret);

        if ($signature === '' || ! hash_equals($expected, $signature)) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $data = json_decode($raw, true);

        if (! is_array($data) || ! is_string($data['event_id'] ?? null) || ! is_string($data['type'] ?? null)) {
            return response()->json(['message' => 'Invalid webhook payload.'], 422);
        }

        $payload = is_array($data['data'] ?? null) ? $data['data'] : (is_array($data['payload'] ?? null) ? $data['payload'] : []);

        $result = $billing->applyGatewayEvent('sepay_saas', $data['event_id'], $data['type'], $payload, null);

        return response()->json([
            'received' => true,
            'outcome' => $result['outcome'],
        ]);
    }
}
