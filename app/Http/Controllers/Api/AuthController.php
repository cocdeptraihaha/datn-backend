<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\ResetPasswordMail;
use App\Models\User;
use App\Services\Tenant\TenantPoolService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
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

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => 'required|email']);

        Password::sendResetLink($request->only('email'), function (User $user, string $token) {
            Mail::to($user->email)->queue(new ResetPasswordMail($token, $user->email));
        });

        // Same response for unknown emails to avoid account enumeration.
        return response()->json([
            'message' => 'Nếu email tồn tại, liên kết đặt lại mật khẩu đã được gửi.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $status = Password::reset($validated, function (User $user, string $password) {
            $user->forceFill(['password' => Hash::make($password)])->save();
            $user->tokens()->delete();
        });

        if ($status === Password::PASSWORD_RESET) {
            return response()->json(['message' => 'Đặt lại mật khẩu thành công.']);
        }

        throw ValidationException::withMessages([
            'email' => ['Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn.'],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $request->user()->load('tenants.domains'),
        ]);
    }

    public function createStore(Request $request, TenantPoolService $poolService): JsonResponse
    {
        $validated = $request->validate([
            'store_id' => ['required', 'string', 'alpha_dash', 'min:3', 'max:100'],
            'domain' => ['required', 'string', 'alpha_dash', 'min:3', 'max:100'],
            'store_name' => ['nullable', 'string', 'max:180'],
        ]);

        $user = $request->user();
        $slug = $validated['domain'];
        $storeName = $validated['store_name'] ?? $validated['store_id'];

        // Claim a pre-provisioned tenant; only create a schema synchronously
        // when the pool is empty.
        $store = $poolService->claim($user, $slug, $storeName)
            ?? $poolService->createFresh($user, $slug, $storeName);

        $fullDomain = $poolService->fullDomain($slug);

        return response()->json([
            'message' => 'Store created successfully.',
            'store' => $store->load('domains'),
            'store_url' => 'http://'.$fullDomain,
        ], 201);
    }
}
