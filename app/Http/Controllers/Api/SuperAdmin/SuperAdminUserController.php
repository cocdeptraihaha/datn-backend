<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\ToggleSuperAdminRequest;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SuperAdminUserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = User::with(['tenants.domains']);

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%");
            });
        }

        if ($request->filled('is_super_admin')) {
            $query->where('is_super_admin', filter_var($request->input('is_super_admin'), FILTER_VALIDATE_BOOLEAN));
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

        $user->is_super_admin = $validated['is_super_admin'];
        $user->save();

        return ApiResponse::entity(
            UserResource::make($user->load('tenants.domains')),
            'User super admin status updated successfully.',
        );
    }
}
