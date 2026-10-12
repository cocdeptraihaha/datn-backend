<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Fulfillment;
use Illuminate\Http\Request;

class FulfillmentController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $fulfillments = Fulfillment::with('order')->latest()->paginate(15);

        return response()->json($fulfillments);
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $fulfillment = Fulfillment::with('order')->findOrFail($id);

        return response()->json($fulfillment);
    }

    /**
     * Update the specified resource in storage.
     */
    public function updateStatus(Request $request, string $id)
    {
        $request->validate([
            'status' => 'required|string',
            'tracking_number' => 'nullable|string',
            'shipping_provider' => 'nullable|string',
        ]);

        $fulfillment = Fulfillment::findOrFail($id);

        $fulfillment->update($request->only([
            'status',
            'tracking_number',
            'shipping_provider',
        ]));

        return response()->json($fulfillment);
    }
}
