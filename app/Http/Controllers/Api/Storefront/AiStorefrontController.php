<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Ai\AiSettingsService;
use App\Services\Ai\AiStorefrontContext;
use App\Services\Ai\AiStorefrontService;
use App\Services\Platform\TenantEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiStorefrontController extends Controller
{
    public function __construct(
        private readonly AiSettingsService $settings,
        private readonly TenantEntitlementService $entitlements,
        private readonly AiStorefrontService $chat,
        private readonly AiStorefrontContext $context,
    ) {}

    public function status(): JsonResponse
    {
        return ApiResponse::item([
            'enabled' => (bool) $this->settings->get()['storefront']
                && $this->entitlements->currentFeatures()['ai_storefront'],
        ]);
    }

    public function chat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'conversation_id' => ['required_with:context_token', 'nullable', 'uuid'],
            'context_token' => ['nullable', 'string', 'max:'.AiStorefrontContext::MAX_TOKEN_LENGTH],
        ]);

        if (! $this->settings->get()['storefront']) {
            return response()->json(['message' => 'Trợ lý cửa hàng đang tắt.'], 403);
        }

        $this->entitlements->requireFeature('ai_storefront');

        $session = $validated['conversation_id'] ?? null;
        $receipt = $validated['context_token'] ?? null;
        $actor = $session === null ? null : $this->context->actor($request);
        $context = $session === null ? null : $this->context->read($receipt, $session, $actor);

        $result = $this->chat->chat($validated['message'], $context, $receipt !== null && $context === null);
        $state = $result['_context'] ?? null;
        unset($result['_context']);

        if ($session !== null) {
            $result['context_token'] = $state === null ? null : $this->context->issue(
                $session,
                $actor,
                array_column($result['products'], 'id'),
                $state['query'],
                $state['budget'],
                $state['category_id'] ?? null,
            );
        }

        return ApiResponse::item($result);
    }
}
