<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreAttributeRequest;
use App\Http\Requests\Tenant\StoreAttributeValueRequest;
use App\Http\Requests\Tenant\UpdateAttributeRequest;
use App\Http\Resources\AttributeResource;
use App\Http\Resources\AttributeValueResource;
use App\Http\Responses\ApiResponse;
use App\Models\Attribute;
use App\Models\AttributeValue;
use Illuminate\Http\JsonResponse;

class TenantAttributeController extends Controller
{
    public function index(): JsonResponse
    {
        $attributes = Attribute::with('values')->latest()->get();

        return ApiResponse::collection(AttributeResource::collection($attributes)->resolve());
    }

    public function store(StoreAttributeRequest $request): JsonResponse
    {
        $attribute = Attribute::create($request->validated());

        return ApiResponse::entity(
            AttributeResource::make($attribute->load('values')),
            'Tạo thuộc tính thành công',
            [],
            201,
        );
    }

    public function show(int $id): JsonResponse
    {
        $attribute = Attribute::with('values')->findOrFail($id);

        return ApiResponse::item(AttributeResource::make($attribute));
    }

    public function update(UpdateAttributeRequest $request, int $id): JsonResponse
    {
        $attribute = Attribute::findOrFail($id);

        $attribute->update($request->validated());

        return ApiResponse::entity(
            AttributeResource::make($attribute->load('values')),
            'Cập nhật thuộc tính thành công',
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $attribute = Attribute::findOrFail($id);
        $attribute->delete();

        return response()->json([
            'message' => 'Xóa thuộc tính thành công',
        ]);
    }

    public function storeValue(StoreAttributeValueRequest $request, int $id): JsonResponse
    {
        $attribute = Attribute::findOrFail($id);

        $value = $attribute->values()->create($request->validated());

        return ApiResponse::entity(
            AttributeValueResource::make($value),
            'Thêm giá trị thuộc tính thành công',
            [],
            201,
        );
    }

    public function destroyValue(int $valueId): JsonResponse
    {
        $value = AttributeValue::findOrFail($valueId);
        $value->delete();

        return response()->json([
            'message' => 'Xóa giá trị thuộc tính thành công',
        ]);
    }
}
