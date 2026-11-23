<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Mail\CustomerResetPasswordMail;
use App\Models\Customer;
use App\Models\CustomerAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class CustomerAuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:customer_accounts,email',
            'phone' => 'nullable|string|max:32',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $account = CustomerAccount::create($validated);
        $customer = $this->tenantCustomerFor($account);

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

        $customer = $this->tenantCustomerFor($account);

        return response()->json($this->sessionPayload($account, $customer));
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'account' => $request->attributes->get('customer_account'),
            'customer' => $request->user(),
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

    /**
     * Each tenant keeps its own customer profile row; the central account owns identity.
     * Existing unlinked customer rows are intentionally not claimed by email (account takeover risk).
     */
    private function tenantCustomerFor(CustomerAccount $account): Customer
    {
        return Customer::firstOrCreate(
            ['customer_account_id' => $account->id],
            [
                'name' => $account->name,
                'email' => $account->email,
                'phone' => $account->phone,
            ],
        );
    }

    private function sessionPayload(CustomerAccount $account, Customer $customer): array
    {
        $tenantId = (string) tenant('id');
        $token = $account->createToken('customer-session:'.$tenantId, [
            'customer',
            'tenant:'.$tenantId,
        ])->plainTextToken;

        return [
            'account' => $account,
            'customer' => $customer,
            'token' => $token,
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
