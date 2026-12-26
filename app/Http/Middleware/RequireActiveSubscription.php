<?php

namespace App\Http\Middleware;

use App\Services\Platform\TenantEntitlementService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireActiveSubscription
{
    public function __construct(private readonly TenantEntitlementService $entitlements) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $this->entitlements->currentTenant();

        if ($tenant === null || ! $this->entitlements->hasActive($tenant)) {
            return response()->json([
                'message' => 'Cửa hàng chưa có gói cước hiệu lực. Vui lòng gia hạn hoặc đăng ký gói để tiếp tục tạo tài nguyên.',
                'code' => 'subscription_required',
            ], 422);
        }

        return $next($request);
    }
}
