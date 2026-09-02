<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantProductController extends Controller
{
    public function index(): JsonResponse
    {
        $products = Product::with(['category', 'variants.attributeValues.attribute'])->get();

        return response()->json([
            'tenant' => tenant('id'),
            'products' => $products,
        ]);
    }
}
