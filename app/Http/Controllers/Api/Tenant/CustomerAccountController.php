<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class CustomerAccountController extends Controller
{
    public function orders(Request $request)
    {
        $orders = $request->user()->orders()
            ->with(['items'])
            ->orderBy('created_at', 'desc')
            ->paginate(15);

        return response()->json($orders);
    }

    public function showOrder(Request $request, $orderNumber)
    {
        $order = $request->user()->orders()
            ->with(['items'])
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        return response()->json($order);
    }

    public function updateProfile(Request $request)
    {
        $customer = $request->user();

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => 'nullable|email|max:255',
            'gender' => 'nullable|string|in:male,female,other',
        ]);

        $customer->update($validated);

        return response()->json($customer);
    }

    public function updatePassword(Request $request)
    {
        $customer = $request->user();

        $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:6|confirmed',
        ]);

        if (!Hash::check($request->current_password, $customer->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Mật khẩu hiện tại không chính xác.'],
            ]);
        }

        $customer->update([
            'password' => Hash::make($request->password),
        ]);

        return response()->json(['message' => 'Password updated successfully']);
    }

    public function addresses(Request $request)
    {
        return response()->json($request->user()->default_address ?? []);
    }

    public function updateAddresses(Request $request)
    {
        $validated = $request->validate([
            'address' => 'required|array',
            'address.street' => 'required|string',
            'address.city' => 'required|string',
            'address.district' => 'required|string',
            'address.ward' => 'required|string',
        ]);

        $customer = $request->user();
        $customer->update([
            'default_address' => $validated['address'],
        ]);

        return response()->json($customer->default_address);
    }
}
