<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\PlatformSettingHistory;
use App\Services\Platform\PlatformSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;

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

        if (isset($validated['settings']['platform.maintenance'])) {
            $this->notifyMaintenance();
        }

        return ApiResponse::entity(['settings' => $settings, 'maintenance' => $this->settings->maintenance()], 'Platform settings updated.');
    }

    public function history(): JsonResponse
    {
        return ApiResponse::collection($this->settings->history());
    }

    public function restore(Request $request, int $history): JsonResponse
    {
        $entry = PlatformSettingHistory::query()->findOrFail($history);
        $validated = $request->validate(['reason' => 'nullable|string|max:500']);

        $settings = $this->settings->restore($history, $request->user(), $validated['reason'] ?? null);

        if ($entry->key === 'platform.maintenance') {
            $this->notifyMaintenance();
        }

        return ApiResponse::entity(['settings' => $settings, 'maintenance' => $this->settings->maintenance()], 'Platform settings restored.');
    }

    public function supportContact(): JsonResponse
    {
        return response()->json([
            'support_email' => $this->settings->supportEmail(),
        ])->header('Cache-Control', 'no-store');
    }

    public function status(string $scope): JsonResponse
    {
        $maintenance = $this->settings->maintenance();
        $enabled = $maintenance['enabled'] && in_array($scope, $maintenance['scopes'], true);

        return response()->json([
            'enabled' => $enabled,
            'message' => $enabled ? $maintenance['message'] : '',
        ])->header('Cache-Control', 'no-store');
    }

    private function notifyMaintenance(): void
    {
        if (config('broadcasting.default') !== 'reverb') {
            return;
        }

        try {
            Broadcast::connection('reverb')->broadcast(['platform.maintenance'], 'maintenance.changed', []);
        } catch (\Throwable) {
            Log::warning('Maintenance broadcast failed');
        }
    }
}
