<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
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

        $users = $query->latest('created_at')->paginate($request->input('per_page', 15));

        return response()->json($users);
    }

    public function toggleSuperAdmin(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'is_super_admin' => 'required|boolean',
        ]);

        $currentUser = $request->user();
        if ($currentUser->id === $user->id && ! $validated['is_super_admin']) {
            return response()->json([
                'message' => 'You cannot revoke your own Super Admin privilege.',
            ], 422);
        }

        $user->is_super_admin = $validated['is_super_admin'];
        $user->save();

        return response()->json([
            'message' => 'User super admin status updated successfully.',
            'user' => $user->load('tenants.domains'),
        ]);
    }
}
