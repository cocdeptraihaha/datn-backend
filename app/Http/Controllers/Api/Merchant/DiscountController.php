<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreDiscountRequest;
use App\Http\Requests\Tenant\UpdateDiscountRequest;
use App\Http\Resources\DiscountResource;
use App\Http\Responses\ApiResponse;
use App\Models\Discount;
use Illuminate\Http\JsonResponse;

class DiscountController extends Controller
{
    public function index(): JsonResponse
    {
        return ApiResponse::collection(DiscountResource::collection(Discount::latest()->get())->resolve());
    }

    public function store(StoreDiscountRequest $request): JsonResponse
    {
        $discount = Discount::create($request->validated());

        return ApiResponse::item(DiscountResource::make($discount), 201);
    }

    public function show(Discount $discount): JsonResponse
    {
        return ApiResponse::item(DiscountResource::make($discount));
    }

    public function update(UpdateDiscountRequest $request, Discount $discount): JsonResponse
    {
        $discount->update($request->validated());

        return ApiResponse::item(DiscountResource::make($discount));
    }

    public function destroy(Discount $discount): JsonResponse
    {
        $discount->delete();

        return response()->json(null, 204);
    }
}
