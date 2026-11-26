<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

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
            'gender' => 'nullable|string|in:male,female,other',
        ]);

        $customer->update($validated);

        // Keep the central identity name in sync; email changes stay out of the storefront.
        if (isset($validated['name'])) {
            $request->attributes->get('customer_account')?->update(['name' => $validated['name']]);
        }

        return response()->json($customer);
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
            'address.district' => 'nullable|string',
            'address.ward' => 'required|string',
            'address.province_code' => 'nullable|integer',
            'address.ward_code' => 'nullable|integer',
        ]);

        $customer = $request->user();
        $customer->update([
            'default_address' => $validated['address'],
        ]);

        return response()->json($customer->default_address);
    }
}
