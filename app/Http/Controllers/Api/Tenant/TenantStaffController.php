<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateStaffMemberRequest;
use App\Http\Resources\StaffResource;
use App\Http\Responses\ApiResponse;
use App\Models\UserTenant;
use App\Support\StaffPermissionCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    public function update(UpdateStaffMemberRequest $request, UserTenant $staff): JsonResponse
    {
        abort_unless((string) $staff->tenant_id === (string) tenant('id'), 404);

        if ($staff->role !== 'staff') {
            return response()->json(['message' => 'Chỉ có thể cập nhật quyền cho nhân viên.'], 422);
        }

        $staff->update([
            'permissions' => StaffPermissionCatalog::permissionsForGroups($request->validated()['groups']),
        ]);

        return ApiResponse::entity(
            StaffResource::make($staff->load('user:id,name,email,is_super_admin')),
            'Đã cập nhật quyền nhân viên.',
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
