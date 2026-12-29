<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ForgotPasswordRequest;
use App\Http\Requests\Api\LoginRequest;
use App\Http\Requests\Api\RegisterRequest;
use App\Http\Requests\Api\RequestRegisterOtpRequest;
use App\Http\Requests\Api\ResetPasswordRequest;
use App\Http\Requests\Api\StoreCreationRequest;
use App\Http\Resources\TenantResource;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Mail\ResetPasswordMail;
use App\Models\User;
use App\Services\Auth\AccessTokenService;
use App\Services\Auth\CentralUserEmailResolver;
use App\Services\Auth\MerchantRegistrationOtpService;
use App\Services\Platform\AccountSecurityService;
use App\Services\Subscription\SubscriptionService;
use App\Services\Tenant\TenantPoolService;
use App\Support\TenantStoreUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function requestRegisterOtp(
        RequestRegisterOtpRequest $request,
        MerchantRegistrationOtpService $otp,
    ): JsonResponse {
        $outcome = $otp->send($request->validated('email'), (string) $request->ip());

        if ($outcome['status'] === 'sent') {
            return response()->json(['message' => 'Mã xác minh đã được gửi tới email.']);
        }

        if ($outcome['status'] === 'cooldown') {
            return response()->json([
                'message' => 'Vui lòng chờ '.$outcome['retry_after'].' giây trước khi gửi lại mã.',
                'code' => 'register_otp_cooldown',
                'retry_after' => $outcome['retry_after'],
            ], 429);
        }

        if ($outcome['status'] === 'ip_limited') {
            return response()->json([
                'message' => 'Bạn đã gửi quá nhiều mã. Vui lòng thử lại sau.',
                'code' => 'too_many_requests',
                'retry_after' => $outcome['retry_after'] ?? 600,
            ], 429);
        }

        return response()->json([
            'message' => 'Không thể gửi mã xác minh. Vui lòng thử lại.',
        ], 503);
    }

    public function register(
        RegisterRequest $request,
        MerchantRegistrationOtpService $otp,
        AccessTokenService $tokens,
    ): JsonResponse {
        $validated = $request->validated();

        $result = $otp->verify($validated['email'], (string) $request->ip(), $validated['otp']);

        if ($result === 'ip_limited') {
            return response()->json([
                'message' => 'Bạn đã thử quá nhiều lần. Vui lòng thử lại sau.',
                'code' => 'too_many_attempts',
            ], 429);
        }

        if ($result !== 'ok') {
            throw ValidationException::withMessages([
                'otp' => [
                    $result === 'invalid_code'
                        ? 'Mã xác minh không chính xác.'
                        : 'Mã xác minh không hợp lệ hoặc đã hết hạn.',
                ],
            ]);
        }

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);

        $user->forceFill(['email_verified_at' => now()])->save();

        $issued = $tokens->issue($user, 'auth_token');

        return ApiResponse::entity(UserResource::make($user), null, [
            'token' => $issued['token'],
            'expires_at' => $issued['expires_at']->toIso8601String(),
        ], 201);
    }

    public function login(
        LoginRequest $request,
        AccessTokenService $tokens,
        CentralUserEmailResolver $emails,
    ): JsonResponse {
        $validated = $request->validated();
        $email = trim((string) $validated['email']);

        $user = $emails->resolve($email);
        $security = app(AccountSecurityService::class);
        $ip = $request->ip();
        $userAgent = $request->userAgent();

        if ($user && $user->isLocked()) {
            $security->recordAttempt($email, 'locked', $user, 'account_locked', $ip, $userAgent);

            return response()->json([
                'message' => 'Tài khoản đã bị khóa. Vui lòng liên hệ quản trị viên.',
                'code' => 'account_locked',
            ], 403);
        }

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            $security->recordLoginFailure($user, $email, 'invalid_credentials', $ip, $userAgent);

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $security->recordLoginSuccess($user, $ip, $userAgent);
        $issued = $tokens->issue($user, 'auth_token');

        return ApiResponse::entity(
            UserResource::make($user->load('tenants.domains')),
            null,
            [
                'token' => $issued['token'],
                'expires_at' => $issued['expires_at']->toIso8601String(),
            ],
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

    public function forgotPassword(
        ForgotPasswordRequest $request,
        CentralUserEmailResolver $emails,
    ): JsonResponse {
        $user = $emails->resolve((string) $request->validated('email'));

        if ($user) {
            Password::sendResetLink(['email' => $user->email], function (User $user, string $token) {
                Mail::to($user->email)->queue(new ResetPasswordMail($token, $user->email));
            });
        }

        return response()->json([
            'message' => 'Nếu email tồn tại, liên kết đặt lại mật khẩu đã được gửi.',
        ]);
    }

    public function resetPassword(
        ResetPasswordRequest $request,
        CentralUserEmailResolver $emails,
    ): JsonResponse {
        $validated = $request->validated();
        $user = $emails->resolve((string) $validated['email']);

        if (! $user) {
            throw ValidationException::withMessages([
                'email' => ['Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn.'],
            ]);
        }

        $status = Password::reset(
            array_merge($validated, ['email' => $user->email]),
            function (User $user, string $password) {
                $user->forceFill(['password' => Hash::make($password)])->save();
                $user->tokens()->delete();
            },
        );

        if ($status === Password::PASSWORD_RESET) {
            return response()->json(['message' => 'Đặt lại mật khẩu thành công.']);
        }

        throw ValidationException::withMessages([
            'email' => ['Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn.'],
        ]);
    }

    public function me(Request $request, AccessTokenService $tokens): JsonResponse
    {
        $user = $request->user();

        return ApiResponse::entity(
            UserResource::make($user->load('tenants.domains')),
            null,
            $tokens->expiresAtMeta($user->currentAccessToken()),
        );
    }

    public function createStore(
        StoreCreationRequest $request,
        TenantPoolService $poolService,
        SubscriptionService $subscriptions,
    ): JsonResponse {
        $user = $request->user();

        $validated = $request->validated();

        // Do not wrap fresh PostgreSQL schema provisioning in a central transaction:
        // tenant migrations run through a separate database connection.
        $response = Cache::lock('store-provisioning:'.$user->id, 300)->get(function () use ($user, $validated, $subscriptions, $poolService) {
            $hasGrant = $subscriptions->canProvisionStore($user);
            $purchaseAfterCreation = ! $hasGrant && ($validated['purchase_after_creation'] ?? false)
                && $subscriptions->canCreateUnpaidStore($user);
            if (! $hasGrant && ! $purchaseAfterCreation) {
                return response()->json([
                    'message' => $subscriptions->pendingStore($user)
                        ? 'Vui lòng hoàn tất chọn gói cho cửa hàng đang chờ thanh toán.'
                        : 'Bạn cần đăng ký gói cước trước khi tạo cửa hàng.',
                    'code' => 'subscription_required',
                ], 402);
            }

            $slug = $validated['domain'];
            $storeName = $validated['store_name'] ?? $validated['store_id'];
            $store = $poolService->claim($user, $slug, $storeName, $purchaseAfterCreation)
                ?? $poolService->createFresh($user, $slug, $storeName, $purchaseAfterCreation);

            if (! $purchaseAfterCreation && $subscriptions->attachTenant($user, $store) === null) {
                return response()->json([
                    'message' => 'Gói cước chưa gắn không còn hiệu lực.',
                    'code' => 'subscription_required',
                ], 402);
            }

            $tenant = $store->load('domains');

            return ApiResponse::entity(
                TenantResource::make($tenant),
                'Store created successfully.',
                ['store_url' => TenantStoreUrl::forTenant($tenant), 'requires_payment' => $purchaseAfterCreation],
                201,
            );
        });

        return $response ?: response()->json([
            'message' => 'Cửa hàng đang được tạo. Vui lòng chờ.',
            'code' => 'store_provisioning_in_progress',
        ], 409);
    }
}
