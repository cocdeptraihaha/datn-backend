<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8',
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'user' => $user,
            'token' => $token,
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'user' => $user->load('tenants.domains'),
            'token' => $token,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();

        if ($token) {
            $token->delete();
        }

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $request->user()->load('tenants.domains'),
        ]);
    }

    public function createStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => 'required|string|alpha_dash|unique:tenants,id',
            'domain' => 'required|string|unique:domains,domain',
        ]);

        $user = $request->user();

        // Tenancy resolves tenants by the full request host, so the domain
        // must include the central domain (e.g. "demo.localhost").
        $centralDomain = config('tenancy.central_domains')[0];
        $fullDomain = $validated['domain'] . '.' . $centralDomain;

        // Tenant creation dispatches the CreateDatabase/MigrateDatabase jobs
        // synchronously. Those jobs connect to the tenant database, so the
        // tenant schema must be committed before they run — wrapping this in
        // a DB transaction makes the new schema invisible (PostgreSQL).
        $store = Tenant::create(['id' => $validated['store_id']]);
        $store->domains()->create(['domain' => $fullDomain]);

        UserTenant::create([
            'user_id' => $user->id,
            'tenant_id' => $store->id,
            'role' => 'owner',
        ]);

        return response()->json([
            'message' => 'Store created successfully.',
            'store' => $store->load('domains'),
            'store_url' => 'http://' . $fullDomain
        ], 201);
    }
}
