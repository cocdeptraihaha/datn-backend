<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreStaffRequest;
use App\Http\Resources\StaffResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class TenantStaffController extends Controller
{
    public function index(): JsonResponse
    {
        $memberships = UserTenant::query()
            ->with('user:id,name,email,is_super_admin')
            ->where('tenant_id', tenant('id'))
            ->orderBy('role')
            ->get();

        return ApiResponse::collection(StaffResource::collection($memberships)->resolve());
    }

    public function store(StoreStaffRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $centralConnection = config('tenancy.database.central_connection', config('database.default'));

        $membership = DB::connection($centralConnection)
            ->transaction(function () use ($validated, $centralConnection) {
                $user = User::on($centralConnection)->create([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'password' => Hash::make($validated['password']),
                ]);

                $membership = UserTenant::create([
                    'user_id' => $user->id,
                    'tenant_id' => tenant('id'),
                    'role' => 'staff',
                ]);

                return $membership->load('user:id,name,email,is_super_admin');
            });

        return ApiResponse::entity(
            StaffResource::make($membership),
            'Staff account created successfully.',
            [],
            201,
        );
    }

    public function destroy(Request $request, UserTenant $staff): JsonResponse
    {
        // Giữ nguyên 3 mã khác nhau của bản gốc: 404 (sai tenant), 422 (owner),
        // 403 (admin bị người không phải owner xoá).
        abort_unless((string) $staff->tenant_id === (string) tenant('id'), 404);

        if ($staff->role === 'owner') {
            return response()->json(['message' => 'The store owner cannot be removed.'], 422);
        }

        $actorMembership = UserTenant::query()
            ->where('user_id', $request->user()->id)
            ->where('tenant_id', tenant('id'))
            ->first();

        if ($staff->role === 'admin' && $actorMembership?->role !== 'owner') {
            return response()->json(['message' => 'Only the owner can remove an admin.'], 403);
        }

        $staff->delete();

        return response()->json(['message' => 'Member removed from this store.']);
    }
}
