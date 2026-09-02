<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantInfoController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'tenant_id' => tenant('id'),
            'domain' => $request->getHost(),
            'schema' => tenant('tenancy_db_name'),
            'status' => 'active',
        ]);
    }
}
