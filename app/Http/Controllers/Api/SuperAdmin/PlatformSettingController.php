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
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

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

        if (array_key_exists('platform.maintenance', $validated['settings'])) {
            $this->confirmMaintenancePassword($request);
        }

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

        if ($entry->key === 'platform.maintenance') {
            $this->confirmMaintenancePassword($request);
        }

        $settings = $this->settings->restore($history, $request->user(), $validated['reason'] ?? null);

        if ($entry->key === 'platform.maintenance') {
            $this->notifyMaintenance();
        }

        return ApiResponse::entity(['settings' => $settings, 'maintenance' => $this->settings->maintenance()], 'Platform settings restored.');
    }

    private function confirmMaintenancePassword(Request $request): void
    {
        // Both writes and history restores share the same attempt budget per administrator.
        $key = 'platform:maintenance:confirm:'.$request->user()->getAuthIdentifier();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new TooManyRequestsHttpException(RateLimiter::availableIn($key), 'Vui lòng thử lại sau.');
        }

        try {
            $request->validate(
                ['current_password' => ['bail', 'required', 'string', 'max:1024', 'current_password:sanctum']],
                ['current_password.*' => 'Không thể xác nhận mật khẩu.'],
            );
        } catch (ValidationException $exception) {
            RateLimiter::hit($key, 60);

            throw $exception;
        }

        RateLimiter::clear($key);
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
