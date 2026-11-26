<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ForgotPasswordRequest;
use App\Http\Requests\Api\LoginRequest;
use App\Http\Requests\Api\RegisterRequest;
use App\Http\Requests\Api\ResetPasswordRequest;
use App\Http\Requests\Api\StoreCreationRequest;
use App\Http\Resources\TenantResource;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Mail\ResetPasswordMail;
use App\Models\User;
use App\Services\Subscription\SubscriptionService;
use App\Services\Tenant\TenantPoolService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return ApiResponse::entity(UserResource::make($user), null, ['token' => $token], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = User::where('email', $validated['email'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            // Giữ nguyên 422 trên key `email` của bản gốc.
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return ApiResponse::entity(
            UserResource::make($user->load('tenants.domains')),
            null,
            ['token' => $token],
        );
    }

    public function logout(Request $request): JsonResponse
    {
        // Idempotent: a missing or already-revoked token still ends with success.
        $token = $request->user('sanctum')?->currentAccessToken();

        if ($token) {
            $token->delete();
        }

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        Password::sendResetLink($request->validated(), function (User $user, string $token) {
            Mail::to($user->email)->queue(new ResetPasswordMail($token, $user->email));
        });

        // Same response for unknown emails to avoid account enumeration.
        return response()->json([
            'message' => 'Nếu email tồn tại, liên kết đặt lại mật khẩu đã được gửi.',
        ]);
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        // Password::reset cần đúng 3 key token/email/password — `validated()`
        // đã loại bỏ `password_confirmation` nên khớp yêu cầu.
        $validated = $request->validated();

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
        return ApiResponse::item(UserResource::make($request->user()->load('tenants.domains')));
    }

    public function createStore(
        StoreCreationRequest $request,
        TenantPoolService $poolService,
        SubscriptionService $subscriptions,
    ): JsonResponse {
        $user = $request->user();

        // Tài khoản phải có gói cước (dùng thử hoặc trả phí) trước khi tạo
        // cửa hàng. UI chặn trước bằng trang subscription, đây là lớp bảo vệ
        // phía server.
        if (! $subscriptions->hasAccess($user)) {
            // Giữ nguyên 402 + `code` ở root của bản gốc.
            return response()->json([
                'message' => 'Bạn cần đăng ký gói cước trước khi tạo cửa hàng.',
                'code' => 'subscription_required',
            ], 402);
        }

        $validated = $request->validated();

        $slug = $validated['domain'];
        $storeName = $validated['store_name'] ?? $validated['store_id'];

        // Claim a pre-provisioned tenant; only create a schema synchronously
        // when the pool is empty.
        $store = $poolService->claim($user, $slug, $storeName)
            ?? $poolService->createFresh($user, $slug, $storeName);

        // Gói cước của tài khoản được gắn với cửa hàng đầu tiên để hoá đơn và
        // superadmin nhìn thấy đúng tenant.
        $subscriptions->attachTenant($user, $store);

        $fullDomain = $poolService->fullDomain($slug);

        return ApiResponse::entity(
            TenantResource::make($store->load('domains')),
            'Store created successfully.',
            ['store_url' => 'http://'.$fullDomain],
            201,
        );
    }
}
