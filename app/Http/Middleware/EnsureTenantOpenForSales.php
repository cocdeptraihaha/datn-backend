<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\Platform\PlatformSettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Storefront: stop taking new orders while the shop is suspended. Payment
 * callbacks/simulations for existing orders and read-only lookup stay open.
 */
class EnsureTenantOpenForSales
{
    public function __construct(private readonly PlatformSettingsService $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = tenant('id');
        $tenant = $tenantId ? Tenant::query()->find($tenantId) : null;

        if ($tenant === null || $tenant->status !== 'suspended') {
            return $next($request);
        }

        return response()->json([
            'message' => 'Cửa hàng đang tạm dừng nhận đơn. '.($tenant->suspension_reason ?: 'Vui lòng quay lại sau.'),
            'code' => 'tenant_suspended',
            'support_email' => $this->settings->supportEmail(),
        ], 423);
    }
}
