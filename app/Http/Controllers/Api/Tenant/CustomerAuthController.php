<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerAccountResource;
use App\Http\Resources\CustomerResource;
use App\Http\Responses\ApiResponse;
use App\Mail\CustomerLoginOtpMail;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerEmailOtp;
use App\Services\Customer\CustomerSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CustomerAuthController extends Controller
{
    private const OTP_EXPIRES_IN_MINUTES = 10;

    private const OTP_MAX_ATTEMPTS = 5;

    public function __construct(private readonly CustomerSessionService $sessions) {}

    /**
     * Send a passwordless login code. Unknown emails get an account on verify.
     */
    public function requestOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email|max:255',
        ]);

        $email = Str::lower($validated['email']);

        // Only the newest code may be used.
        CustomerEmailOtp::where('email', $email)->whereNull('used_at')->update(['used_at' => now()]);

        $code = (string) random_int(100000, 999999);
        $otp = CustomerEmailOtp::create([
            'email' => $email,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(self::OTP_EXPIRES_IN_MINUTES),
        ]);

        try {
            Mail::to($email)->send(
                new CustomerLoginOtpMail($email, $code, self::OTP_EXPIRES_IN_MINUTES)
            );
        } catch (\Throwable $exception) {
            report($exception);
            $otp->delete();

            return response()->json([
                'message' => 'Không thể gửi mã đăng nhập. Vui lòng thử lại.',
            ], 503);
        }

        if (config('app.customer_otp_log') && ! app()->environment('production')) {
            // E2E-only: read by e2e/full-workflow.spec.ts. Never logs in production.
            Log::info('CUSTOMER_OTP', ['email' => $email, 'code' => $code]);
        }

        return response()->json([
            'message' => 'Mã đăng nhập đã được gửi tới email.',
        ]);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'code' => 'required|digits:6',
        ]);

        $email = Str::lower($validated['email']);

        $otp = CustomerEmailOtp::where('email', $email)
            ->whereNull('used_at')
            ->latest('id')
            ->first();

        if (! $otp || $otp->expires_at->isPast() || $otp->attempts >= self::OTP_MAX_ATTEMPTS) {
            throw ValidationException::withMessages([
                'code' => ['Mã đăng nhập không hợp lệ hoặc đã hết hạn.'],
            ]);
        }

        if (! Hash::check($validated['code'], $otp->code_hash)) {
            $otp->increment('attempts');

            throw ValidationException::withMessages([
                'code' => ['Mã đăng nhập không chính xác.'],
            ]);
        }

        $claimed = CustomerEmailOtp::whereKey($otp->id)->whereNull('used_at')->update(['used_at' => now()]);
        abort_unless($claimed === 1, 422, 'Mã đăng nhập đã được sử dụng.');

        $account = CustomerAccount::whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $account) {
            $account = CustomerAccount::firstOrCreate(
                ['email' => $email],
                [
                    'name' => (string) Str::of($email)->before('@')->replace(['.', '_', '-'], ' ')->headline(),
                    'phone' => null,
                    // Passwordless accounts still satisfy the existing NOT NULL column.
                    'password' => Str::random(64),
                ],
            );
        }

        $customer = $this->sessions->tenantCustomerFor($account);

        return response()->json($this->sessionPayload($account, $customer));
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::item([
            'account' => CustomerAccountResource::make($request->attributes->get('customer_account')),
            'customer' => CustomerResource::make($request->user()),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->attributes->get('customer_token')?->delete();

        return response()->json(['message' => 'Đã đăng xuất khỏi cửa hàng này.']);
    }

    public function logoutAll(Request $request): JsonResponse
    {
        $account = $request->attributes->get('customer_account');
        $account?->tokens()->delete();

        return response()->json(['message' => 'Đã đăng xuất khỏi tất cả cửa hàng.']);
    }

    private function sessionPayload(CustomerAccount $account, Customer $customer): array
    {
        // Dạng D (protocol): giữ PHẲNG vì frontend lưu nguyên payload này làm
        // phiên đăng nhập và đọc thẳng `token`/`account`/`customer`.
        return [
            'account' => CustomerAccountResource::make($account),
            'customer' => CustomerResource::make($customer),
            'token' => $this->sessions->issueToken($account),
        ];
    }
}
