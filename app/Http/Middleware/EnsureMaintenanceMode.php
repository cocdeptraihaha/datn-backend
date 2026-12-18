<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Platform\PlatformPermissionService;
use App\Services\Platform\PlatformSettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMaintenanceMode
{
    public function __construct(private readonly PlatformSettingsService $settings) {}

    public function handle(Request $request, Closure $next, string $scope): Response
    {
        if (! $this->settings->maintenanceEnabledFor($scope)) {
            return $next($request);
        }

        if ($request->attributes->get('support_access_session') !== null) {
            return $next($request);
        }

        $user = $request->user();
        if ($user instanceof User && app(PlatformPermissionService::class)->isPlatformUser($user)
            && str_starts_with(trim($request->path(), '/'), 'api/superadmin')) {
            return $next($request);
        }

        $maintenance = $this->settings->maintenance();

        return response()->json([
            'message' => $maintenance['message'],
            'code' => 'maintenance',
            'scope' => $scope,
        ], 503);
    }
}
