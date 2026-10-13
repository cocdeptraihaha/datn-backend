<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\ReturnService;
use App\Models\OrderReturn;
use Exception;

class ReturnController extends Controller
{
    protected ReturnService $returnService;

    public function __construct(ReturnService $returnService)
    {
        $this->returnService = $returnService;
    }

    public function processReturn(Request $request, $orderId)
    {
        $request->validate([
            'reason' => 'required|string|max:255',
            'status' => 'nullable|in:pending,received,restocked',
        ]);

        try {
            $orderReturn = $this->returnService->processReturn(
                $orderId,
                $request->input('reason'),
                $request->input('status', 'pending')
            );
            return response()->json([
                'message' => 'Return processed successfully',
                'data' => $orderReturn
            ], 201);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    public function restockReturn($returnId)
    {
        try {
            $orderReturn = $this->returnService->restockReturn($returnId);
            return response()->json([
                'message' => 'Return restocked successfully',
                'data' => $orderReturn
            ], 200);
        } catch (Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    public function index()
    {
        $returns = OrderReturn::with('order')->latest()->paginate(20);
        return response()->json($returns);
    }
}
