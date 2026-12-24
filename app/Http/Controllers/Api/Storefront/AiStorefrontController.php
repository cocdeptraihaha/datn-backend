<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Ai\AiSettingsService;
use App\Services\Ai\AiStorefrontService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiStorefrontController extends Controller
{
    public function __construct(
        private readonly AiSettingsService $settings,
        private readonly AiStorefrontService $chat,
    ) {}

    public function status(): JsonResponse
    {
        return ApiResponse::item([
            'enabled' => (bool) $this->settings->get()['storefront'],
        ]);
    }

    public function chat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:500'],
        ]);

        if (! $this->settings->get()['storefront']) {
            return response()->json(['message' => 'Trợ lý cửa hàng đang tắt.'], 403);
        }

        return ApiResponse::item($this->chat->chat($validated['message']));
    }
}
