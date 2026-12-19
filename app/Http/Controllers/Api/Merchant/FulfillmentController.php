<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateFulfillmentStatusRequest;
use App\Http\Resources\FulfillmentResource;
use App\Http\Responses\ApiResponse;
use App\Models\Fulfillment;
use Illuminate\Http\JsonResponse;

class FulfillmentController extends Controller
{
    public function index(): JsonResponse
    {
        return ApiResponse::paginated(
            Fulfillment::with('order')->latest()->paginate(15)
                ->through(fn (Fulfillment $fulfillment) => FulfillmentResource::make($fulfillment)->resolve()),
        );
    }

    public function show(string $id): JsonResponse
    {
        $fulfillment = Fulfillment::with('order')->findOrFail($id);

        return ApiResponse::item(FulfillmentResource::make($fulfillment));
    }

    public function updateStatus(UpdateFulfillmentStatusRequest $request, string $id): JsonResponse
    {
        $fulfillment = Fulfillment::findOrFail($id);

        $fulfillment->update($request->validated());

        return ApiResponse::item(FulfillmentResource::make($fulfillment));
    }
}
