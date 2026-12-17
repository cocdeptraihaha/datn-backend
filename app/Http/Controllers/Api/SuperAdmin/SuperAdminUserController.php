<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\ToggleSuperAdminRequest;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\Platform\AuditLogger;
use App\Services\Platform\PlatformPermissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SuperAdminUserController extends Controller
{
    public function __construct(
        private readonly PlatformPermissionService $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = User::with(['tenants.domains']);

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->whereLike('name', "%{$search}%")
                    ->orWhereLike('email', "%{$search}%");
            });
        }

        if ($request->filled('is_super_admin')) {
            $query->where('is_super_admin', filter_var($request->input('is_super_admin'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('platform_role')) {
            $query->where('platform_role', $request->input('platform_role'));
        }

        if ($request->filled('locked')) {
            $locked = filter_var($request->input('locked'), FILTER_VALIDATE_BOOLEAN);
            $locked ? $query->whereNotNull('locked_at') : $query->whereNull('locked_at');
        }

        return ApiResponse::paginated(
            $query->latest('created_at')->paginate($request->input('per_page', 15))
                ->through(fn (User $user) => UserResource::make($user)->resolve()),
        );
    }

    public function toggleSuperAdmin(ToggleSuperAdminRequest $request, User $user): JsonResponse
    {
        $validated = $request->validated();
        $currentUser = $request->user();

        // Giữ nguyên 422 khi tự thu quyền (authorize() sẽ biến thành 403).
        if ($currentUser->id === $user->id && ! $validated['is_super_admin']) {
            return response()->json([
                'message' => 'You cannot revoke your own Super Admin privilege.',
            ], 422);
        }

        $targetStatus = (bool) $validated['is_super_admin'];
        $wasSuperAdmin = $this->permissions->isSuperAdmin($user);

        if (! $this->permissions->isSuperAdmin($currentUser)) {
            return response()->json(['message' => 'Forbidden: Super Admin access required.'], 403);
        }

        if (! $targetStatus && $wasSuperAdmin && ! $this->permissions->hasAnotherSuperAdmin($user->id)) {
            throw ValidationException::withMessages([
                'is_super_admin' => ['Không thể thu hồi quyền super admin cuối cùng.'],
            ]);
        }

        $before = ['is_super_admin' => (bool) $user->is_super_admin, 'platform_role' => $user->platform_role];

        if ($targetStatus) {
            $user->forceFill([
                'is_super_admin' => true,
                'platform_role' => 'super_admin',
            ])->save();
        } else {
            // Tắt super admin đồng thời gỡ sạch quyền nền tảng để phiên hiện tại
            // không còn đường truy cập qua vai trò cũ.
            $user->forceFill([
                'is_super_admin' => false,
                'platform_role' => null,
            ])->save();
        }

        $this->audit->record($currentUser, 'user.super_admin_toggled', 'user', $user->id, 'success', null, [
            'before' => $before,
            'after' => ['is_super_admin' => (bool) $user->is_super_admin, 'platform_role' => $user->platform_role],
        ]);

        return ApiResponse::entity(
            UserResource::make($user->load('tenants.domains')),
            'User super admin status updated successfully.',
        );
    }
}
