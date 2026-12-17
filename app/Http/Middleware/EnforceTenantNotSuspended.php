<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\Platform\PlatformSettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforce a suspended shop: merchant writes are blocked (except sending
 * support tickets), reads keep working and show the reason/support contact.
 */
class EnforceTenantNotSuspended
{
    public function __construct(private readonly PlatformSettingsService $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = tenant('id');
        $tenant = $tenantId ? Tenant::query()->find($tenantId) : null;

        if ($tenant === null || $tenant->status !== 'suspended') {
            return $next($request);
        }

        $request->attributes->set('tenant_suspended', true);

        $method = strtoupper($request->method());
        $path = trim($request->path(), '/');

        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        // Owner can still contact support while the shop is suspended.
        if (str_contains($path, 'admin/support-tickets')) {
            return $next($request);
        }

        return response()->json([
            'message' => 'Cửa hàng đang tạm dừng. '.($tenant->suspension_reason ?: 'Vui lòng liên hệ hỗ trợ.'),
            'code' => 'tenant_suspended',
            'tenant_status' => 'suspended',
            'reason' => $tenant->suspension_reason,
            'support_email' => $this->settings->supportEmail(),
        ], 423);
    }
}
