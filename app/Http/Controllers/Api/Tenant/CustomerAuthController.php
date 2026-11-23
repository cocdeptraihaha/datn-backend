<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Mail\CustomerResetPasswordMail;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerSsoCode;
use App\Services\Customer\CustomerSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class CustomerAuthController extends Controller
{
    public function __construct(private readonly CustomerSessionService $sessions) {}

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone' => 'nullable|string|max:32',
            'password' => 'required|string|min:8|confirmed',
        ]);

        // Checked through the central model: validation rules use the default
        // connection, which is the tenant one inside storefront requests.
        if (CustomerAccount::where('email', $validated['email'])->exists()) {
            throw ValidationException::withMessages([
                'email' => ['Email đã được sử dụng.'],
            ]);
        }

        $account = CustomerAccount::create($validated);
        $customer = $this->sessions->tenantCustomerFor($account);

        return response()->json($this->sessionPayload($account, $customer), 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $account = CustomerAccount::where('email', $validated['email'])->first();

        if (! $account || ! Hash::check($validated['password'], $account->password)) {
            throw ValidationException::withMessages([
                'email' => ['Thông tin đăng nhập không chính xác.'],
            ]);
        }

        $customer = $this->sessions->tenantCustomerFor($account);

        return response()->json($this->sessionPayload($account, $customer));
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'account' => $request->attributes->get('customer_account'),
            'customer' => $request->user(),
        ]);
    }

    /**
     * Exchange a one-time root SSO code for a tenant-scoped session.
     */
    public function ssoExchange(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => 'required|string']);

        $record = CustomerSsoCode::where('code_hash', hash('sha256', $validated['code']))->first();

        if (! $record || $record->used_at !== null || $record->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'code' => ['Mã đăng nhập không hợp lệ hoặc đã hết hạn.'],
            ]);
        }

        abort_unless(
            (string) $record->tenant_id === (string) tenant('id'),
            403,
            'Mã đăng nhập không thuộc cửa hàng này.',
        );

        $claimed = CustomerSsoCode::whereKey($record->id)->whereNull('used_at')->update(['used_at' => now()]);
        abort_unless($claimed === 1, 422, 'Mã đăng nhập đã được sử dụng.');

        $account = CustomerAccount::find($record->customer_account_id);
        abort_if(! $account, 422, 'Tài khoản không tồn tại.');

        $customer = $this->sessions->tenantCustomerFor($account);

        return response()->json($this->sessionPayload($account, $customer));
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

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => 'required|email']);

        Password::broker('customer_accounts')->sendResetLink(
            $request->only('email'),
            function (CustomerAccount $account, string $token) use ($request) {
                $url = $this->storefrontUrl($request, '/account/reset-password').'?'.http_build_query([
                    'token' => $token,
                    'email' => $account->email,
                ]);

                Mail::to($account->email)->queue(new CustomerResetPasswordMail($url, $account->email));
            },
        );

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

        $status = Password::broker('customer_accounts')->reset(
            $validated,
            function (CustomerAccount $account, string $password) {
                $account->forceFill(['password' => Hash::make($password)])->save();
                $account->tokens()->delete();
            },
        );

        if ($status === Password::PASSWORD_RESET) {
            return response()->json(['message' => 'Đặt lại mật khẩu thành công.']);
        }

        throw ValidationException::withMessages([
            'email' => ['Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn.'],
        ]);
    }

    private function sessionPayload(CustomerAccount $account, Customer $customer): array
    {
        return [
            'account' => $account,
            'customer' => $customer,
            'token' => $this->sessions->issueToken($account),
        ];
    }

    /**
     * Reset links must point at the storefront host the request came from, not the API host.
     */
    private function storefrontUrl(Request $request, string $path): string
    {
        $port = (string) config('app.frontend_port');

        return $request->getScheme().'://'.$request->getHost()
            .($port !== '' ? ':'.$port : '')
            .$path;
    }
}
