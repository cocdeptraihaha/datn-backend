<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $perPage = $request->input('per_page', 15);
        $customers = Customer::paginate($perPage);

        return response()->json([
            'data' => $customers->items(),
            'meta' => [
                'current_page' => $customers->currentPage(),
                'last_page' => $customers->lastPage(),
                'per_page' => $customers->perPage(),
                'total' => $customers->total(),
            ]
        ]);
    }

    /**
     * Display the specified resource.
     */
    public function show(Customer $customer)
    {
        return response()->json([
            'data' => $customer
        ]);
    }

    /**
     * Update loyalty points for the specified customer.
     */
    public function updateLoyaltyPoints(Request $request, Customer $customer)
    {
        $request->validate([
            'points' => 'required|integer',
            'type' => 'required|in:add,subtract'
        ]);

        $points = (int) $request->input('points');

        if ($request->input('type') === 'add') {
            $customer->loyalty_points += $points;
        } else {
            $customer->loyalty_points = max(0, $customer->loyalty_points - $points);
        }

        $customer->save();

        return response()->json([
            'message' => 'Loyalty points updated successfully',
            'data' => $customer
        ]);
    }
}
