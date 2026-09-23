<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantAdminController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        $totalOrders = Order::count();
        $openOrders = Order::where('status', 'open')->count();
        $totalRevenue = Order::where('status', '!=', 'cancelled')->sum('grand_total');
        $totalProducts = Product::count();
        $totalCategories = Category::count();
        $totalCustomers = Customer::count();

        $recentOrders = Order::with('items')
            ->latest('created_at')
            ->limit(5)
            ->get();

        return response()->json([
            'message' => 'Welcome to store admin panel',
            'tenant' => tenant('id'),
            'metrics' => [
                'total_orders' => $totalOrders,
                'open_orders' => $openOrders,
                'total_revenue' => (float) $totalRevenue,
                'total_products' => $totalProducts,
                'total_categories' => $totalCategories,
                'total_customers' => $totalCustomers,
            ],
            'recent_orders' => $recentOrders,
        ]);
    }
}
