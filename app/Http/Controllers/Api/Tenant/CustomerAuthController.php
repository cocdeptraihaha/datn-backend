<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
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
}
