<?php

namespace App\Http\Controllers\Api\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Tenant;
use App\Services\Platform\PlatformSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InfoController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $tenantId = tenant('id');
        $record = $tenantId ? Tenant::query()->find($tenantId) : null;
        abort_if($record === null, 404);

        $status = (string) $record->status;
        $storeName = tenant('store_name') ?? $tenantId;

        $payload = [
            // `tenant` is the key the frontend uses to resolve the current store
            // (role/permissions, header). `tenant_id` is kept for API clients —
            // cả hai cùng giá trị và đều phải giữ.
            'tenant' => $tenantId,
            'tenant_id' => $tenantId,
            'name' => $storeName,
            'store_name' => $storeName,
            'domain' => $request->getHost(),
            'schema' => tenant('tenancy_db_name'),
            'theme_color' => tenant('theme_color') ?? '#000000',
            'status' => $status,
        ];

        if ($status === 'suspended') {
            $payload['open_for_sales'] = false;
            $payload['notice'] = $this->suspendedNotice($record);
        }

        return ApiResponse::item($payload);
    }

    public function status(Request $request): JsonResponse
    {
        $tenantId = tenant('id');
        $record = $tenantId ? Tenant::query()->find($tenantId) : null;
        abort_if($record === null, 404);

        $status = (string) $record->status;

        return ApiResponse::item([
            'tenant' => $tenantId,
            'tenant_id' => $tenantId,
            'status' => $status,
            'open_for_sales' => $status === 'active',
            'notice' => $status === 'suspended' ? $this->suspendedNotice($record) : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function suspendedNotice(?Tenant $tenant): array
    {
        $settings = app(PlatformSettingsService::class);

        return [
            'code' => 'tenant_suspended',
            'message' => 'Cửa hàng tạm dừng nhận đơn. Vui lòng quay lại sau hoặc liên hệ hỗ trợ.',
            'suspended' => true,
            'suspended_at' => $tenant?->suspended_at?->toIso8601String(),
            'suspension_until' => $tenant?->suspension_until?->toIso8601String(),
            'support_email' => $settings->supportEmail(),
        ];
    }
}
