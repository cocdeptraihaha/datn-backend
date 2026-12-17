<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PlatformSettingHistory;
use App\Services\Platform\PlatformSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class PlatformSettingController extends Controller
{
    public function __construct(private readonly PlatformSettingsService $settings) {}

    public function index(): JsonResponse
    {
        return ApiResponse::item([
            'settings' => $this->settings->publicSettings(),
            'maintenance' => $this->settings->maintenance(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'settings' => 'required|array|min:1',
            'reason' => 'nullable|string|max:500',
        ]);

        $settings = $this->settings->update($validated['settings'], $request->user(), $validated['reason'] ?? null);

        return ApiResponse::entity(['settings' => $settings, 'maintenance' => $this->settings->maintenance()], 'Platform settings updated.');
    }

    public function history(): JsonResponse
    {
        return ApiResponse::collection($this->settings->history());
    }

    public function restore(Request $request, int $history): JsonResponse
    {
        PlatformSettingHistory::query()->findOrFail($history);
        $validated = $request->validate(['reason' => 'nullable|string|max:500']);

        $settings = $this->settings->restore($history, $request->user(), $validated['reason'] ?? null);

        return ApiResponse::entity(['settings' => $settings, 'maintenance' => $this->settings->maintenance()], 'Platform settings restored.');
    }

    public function testEmail(Request $request): JsonResponse
    {
        $validated = $request->validate(['email' => 'required|email']);

        try {
            $this->settings->sendTestEmail($validated['email'], $request->user());
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => 'test_email_failed',
            ], 502);
        }

        return response()->json(['message' => 'Test email sent.']);
    }
}
