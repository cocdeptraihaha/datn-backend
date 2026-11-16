<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\UserTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminAccessController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $membership = UserTenant::query()
            ->where('user_id', $request->user()->id)
            ->where('tenant_id', tenant('id'))
            ->firstOrFail();

        return response()->json([
            'tenant' => tenant('id'),
            'role' => $membership->role,
            'permissions' => config('tenant_permissions.'.$membership->role, []),
        ]);
    }
}
