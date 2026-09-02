<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantAdminController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'Welcome to store admin panel',
            'tenant' => tenant('id'),
            'user' => $request->user(),
        ]);
    }
}
