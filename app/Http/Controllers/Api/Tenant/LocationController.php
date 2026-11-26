<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreLocationRequest;
use App\Http\Requests\Tenant\UpdateLocationRequest;
use App\Http\Resources\LocationResource;
use App\Http\Responses\ApiResponse;
use App\Models\Location;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class LocationController extends Controller
{
    public function index(): JsonResponse
    {
        return ApiResponse::collection(LocationResource::collection(Location::all())->resolve());
    }

    public function store(StoreLocationRequest $request): JsonResponse
    {
        $validated = $request->validated();

        if (! empty($validated['is_default'])) {
            Location::query()->update(['is_default' => false]);
        }

        $location = Location::create($validated);

        // Endpoint này lịch sử trả 200 (không phải 201); frontend và test phụ thuộc.
        return ApiResponse::item(LocationResource::make($location));
    }

    public function show(Location $location): JsonResponse
    {
        return ApiResponse::item(LocationResource::make($location));
    }

    public function update(UpdateLocationRequest $request, Location $location): JsonResponse
    {
        $validated = $request->validated();

        if (! empty($validated['is_default'])) {
            Location::where('id', '!=', $location->id)->update(['is_default' => false]);
        }

        $location->update($validated);

        return ApiResponse::item(LocationResource::make($location));
    }

    public function destroy(Location $location): Response
    {
        $location->delete();

        return response()->noContent();
    }
}
