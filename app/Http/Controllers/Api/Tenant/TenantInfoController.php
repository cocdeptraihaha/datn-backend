<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantInfoController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $storeName = tenant('store_name') ?? tenant('id');

        return ApiResponse::item([
            // `tenant` is the key the frontend uses to resolve the current store
            // (role/permissions, header). `tenant_id` is kept for API clients —
            // cả hai cùng giá trị và đều phải giữ.
            'tenant' => tenant('id'),
            'tenant_id' => tenant('id'),
            'name' => $storeName,
            'store_name' => $storeName,
            'domain' => $request->getHost(),
            'schema' => tenant('tenancy_db_name'),
            'theme_color' => tenant('theme_color') ?? '#000000',
            'status' => 'active',
        ]);
    }
}
