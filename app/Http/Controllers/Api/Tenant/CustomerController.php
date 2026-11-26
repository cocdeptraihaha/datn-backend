<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateLoyaltyPointsRequest;
use App\Http\Resources\CustomerResource;
use App\Http\Responses\ApiResponse;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CustomerController extends Controller
{
    /**
     * Orders that count as a purchase (cancelled orders are excluded from stats).
     */
    private function purchasedOrders(): \Closure
    {
        return fn ($query) => $query->where('status', '!=', 'cancelled');
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'search' => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|min:1|max:100',
            'has_orders' => 'nullable|boolean',
        ])->validate();

        $purchased = $this->purchasedOrders();

        $query = Customer::query()
            ->withCount(['orders as orders_count' => $purchased])
            ->withSum(['orders as total_spent' => $purchased], 'grand_total')
            ->withMax(['orders as last_order_at' => $purchased], 'created_at');

        if (! empty($validated['search'])) {
            $search = mb_strtolower(trim($validated['search']));
            $like = '%'.$search.'%';

            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE ?", [$like])
                    ->orWhereRaw('LOWER(phone) LIKE ?', [$like]);
            });
        }

        if ($request->boolean('has_orders')) {
            $query->whereHas('orders', $purchased);
        }

        $customers = $query
            // Buyers with recent orders first; customers who never bought last.
            ->orderByRaw('last_order_at DESC NULLS LAST')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 15);

        // Mỗi row là Customer resource + 3 chỉ số mua hàng; đây là envelope
        // dựng tay (không phải paginator mặc định), nên build thẳng.
        $rows = $customers->getCollection()->map(fn (Customer $customer) => [
            ...CustomerResource::make($customer)->resolve(),
            'orders_count' => (int) ($customer->orders_count ?? 0),
            'total_spent' => (float) ($customer->total_spent ?? 0),
            'last_order_at' => $customer->last_order_at,
        ])->all();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $customers->currentPage(),
                'last_page' => $customers->lastPage(),
                'per_page' => $customers->perPage(),
                'total' => $customers->total(),
                'summary' => [
                    'total_customers' => Customer::count(),
                    'buyers' => Customer::whereHas('orders', $purchased)->count(),
                    'total_spent' => (float) Order::where('status', '!=', 'cancelled')->sum('grand_total'),
                ],
            ],
        ]);
    }

    /**
     * Display the specified resource with purchase history.
     */
    public function show(Customer $customer): JsonResponse
    {
        $ordersQuery = fn () => $customer->orders()->where('status', '!=', 'cancelled');

        $stats = [
            'orders_count' => $ordersQuery()->count(),
            'total_spent' => (float) $ordersQuery()->sum('grand_total'),
            'last_order_at' => $ordersQuery()->max('created_at'),
            'first_order_at' => $ordersQuery()->min('created_at'),
        ];

        $orders = $customer->orders()
            ->withCount('items')
            ->latest('created_at')
            ->limit(20)
            ->get([
                'id',
                'order_number',
                'status',
                'financial_status',
                'fulfillment_status',
                'payment_method',
                'grand_total',
                'created_at',
            ]);

        return ApiResponse::entity(
            [
                ...CustomerResource::make($customer)->resolve(),
                ...$stats,
            ],
            null,
            ['orders' => $orders->toArray()],
        );
    }

    /**
     * Update loyalty points for the specified customer.
     */
    public function updateLoyaltyPoints(UpdateLoyaltyPointsRequest $request, Customer $customer): JsonResponse
    {
        $points = (int) $request->validated('points');

        if ($request->validated('type') === 'add') {
            $customer->loyalty_points += $points;
        } else {
            $customer->loyalty_points = max(0, $customer->loyalty_points - $points);
        }

        $customer->save();

        return ApiResponse::entity(
            CustomerResource::make($customer),
            'Loyalty points updated successfully',
        );
    }
}
