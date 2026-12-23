<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreAttributeRequest;
use App\Http\Requests\Tenant\StoreAttributeValueRequest;
use App\Http\Requests\Tenant\UpdateAttributeRequest;
use App\Http\Requests\Tenant\UpdateAttributeValueRequest;
use App\Http\Resources\AttributeResource;
use App\Http\Resources\AttributeValueResource;
use App\Http\Responses\ApiResponse;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Services\Catalog\AttributeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class AttributeController extends Controller
{
    public function __construct(
        private readonly AttributeService $attributes,
    ) {}

    public function index(): JsonResponse
    {
        $attributes = Attribute::with(['values' => fn ($query) => $query->withProductsCount()])
            ->latest()
            ->get();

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
        $attribute = Attribute::with(['values' => fn ($query) => $query->withProductsCount()])
            ->findOrFail($id);

        return ApiResponse::item(AttributeResource::make($attribute));
    }

    public function update(UpdateAttributeRequest $request, int $id): JsonResponse
    {
        $attribute = Attribute::findOrFail($id);

        $attribute->update($request->validated());

        return ApiResponse::entity(
            AttributeResource::make(
                $attribute->load(['values' => fn ($query) => $query->withProductsCount()]),
            ),
            'Cập nhật thuộc tính thành công',
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $inUse = DB::transaction(function () use ($id): bool {
            $attribute = Attribute::query()->lockForUpdate()->findOrFail($id);

            AttributeValue::query()
                ->where('attribute_id', $attribute->id)
                ->lockForUpdate()
                ->get(['id']);

            if ($this->attributes->attributeInUse($attribute->id)) {
                return true;
            }

            $attribute->delete();

            return false;
        });

        if ($inUse) {
            return response()->json([
                'message' => 'Thuộc tính đang được dùng cho sản phẩm, không thể xóa.',
            ], 422);
        }

        return response()->json([
            'message' => 'Xóa thuộc tính thành công',
        ]);
    }

    public function storeValue(StoreAttributeValueRequest $request, int $id): JsonResponse
    {
        $attribute = Attribute::findOrFail($id);

        $value = $attribute->values()->create($request->validated());
        $value->setAttribute('products_count', 0);

        return ApiResponse::entity(
            AttributeValueResource::make($value),
            'Thêm giá trị thuộc tính thành công',
            [],
            201,
        );
    }

    public function updateValue(UpdateAttributeValueRequest $request, int $valueId): JsonResponse
    {
        $value = $this->attributes->updateValue($valueId, $request->validated());

        return ApiResponse::entity(
            AttributeValueResource::make($value),
            'Cập nhật giá trị thuộc tính thành công',
        );
    }

    public function destroyValue(int $valueId): JsonResponse
    {
        $inUse = DB::transaction(function () use ($valueId): bool {
            $value = AttributeValue::query()->lockForUpdate()->findOrFail($valueId);

            if ($this->attributes->valueInUse($value)) {
                return true;
            }

            $value->delete();

            return false;
        });

        if ($inUse) {
            return response()->json([
                'message' => 'Giá trị thuộc tính đang được dùng cho sản phẩm, không thể xóa.',
            ], 422);
        }

        return response()->json([
            'message' => 'Xóa giá trị thuộc tính thành công',
        ]);
    }
}
