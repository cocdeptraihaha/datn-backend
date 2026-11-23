<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomerAccount;
use App\Models\CustomerSsoCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\Database\Models\Domain;

class CustomerSsoController extends Controller
{
    /**
     * Central login used by the root site; token is not tenant-scoped.
     */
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

        $token = $account->createToken('customer-sso', ['customer-sso'])->plainTextToken;

        return response()->json([
            'account' => $account,
            'token' => $token,
        ]);
    }

    /**
     * Issue a one-time code bound to the target storefront domain.
     */
    public function code(Request $request): JsonResponse
    {
        $account = $request->user();
        abort_unless($account->tokenCan('customer-sso'), 403, 'Phiên SSO không hợp lệ.');

        $validated = $request->validate([
            'domain' => 'required|string|max:255',
            'state' => 'nullable|string|max:128',
        ]);

        $domain = Domain::where('domain', $validated['domain'])->first();
        abort_if(! $domain, 422, 'Cửa hàng không tồn tại.');

        $tenantId = (string) $domain->tenant_id;

        // Old unused codes for the same shop are useless once a new one is issued.
        CustomerSsoCode::where('customer_account_id', $account->id)
            ->where('tenant_id', $tenantId)
            ->whereNull('used_at')
            ->delete();

        $plainCode = Str::random(64);

        CustomerSsoCode::create([
            'customer_account_id' => $account->id,
            'tenant_id' => $tenantId,
            'code_hash' => hash('sha256', $plainCode),
            'expires_at' => now()->addMinute(),
        ]);

        $port = (string) config('app.frontend_port');
        $redirectUrl = $request->getScheme().'://'.$validated['domain']
            .($port !== '' ? ':'.$port : '')
            .'/account/sso-callback?code='.urlencode($plainCode)
            .(isset($validated['state']) ? '&state='.urlencode($validated['state']) : '');

        return response()->json([
            'redirect_url' => $redirectUrl,
            'expires_in' => 60,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $account = $request->user();
        abort_unless($account->tokenCan('customer-sso'), 403, 'Phiên SSO không hợp lệ.');

        $account->currentAccessToken()?->delete();

        return response()->json(['message' => 'Đã đăng xuất SSO.']);
    }
}
