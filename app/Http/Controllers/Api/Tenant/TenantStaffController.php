<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class TenantStaffController extends Controller
{
    public function index(): JsonResponse
    {
        $memberships = UserTenant::query()
            ->with('user:id,name,email,is_super_admin')
            ->where('tenant_id', tenant('id'))
            ->orderBy('role')
            ->get();

        return response()->json(['staff' => $memberships]);
    }

    public function store(Request $request): JsonResponse
    {
        $centralConnection = config('tenancy.database.central_connection', config('database.default'));
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique($centralConnection.'.users', 'email')],
            'password' => ['required', 'string', 'min:8'],
        ]);

        $membership = DB::connection($centralConnection)
            ->transaction(function () use ($validated) {
                $user = User::on(config('tenancy.database.central_connection', config('database.default')))->create([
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

        return response()->json([
            'message' => 'Staff account created successfully.',
            'staff' => $membership,
        ], 201);
    }

    public function destroy(Request $request, UserTenant $staff): JsonResponse
    {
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
