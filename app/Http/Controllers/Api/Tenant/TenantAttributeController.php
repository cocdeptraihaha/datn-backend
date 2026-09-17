<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\AttributeValue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TenantAttributeController extends Controller
{
    public function index(): JsonResponse
    {
        $attributes = Attribute::with('values')->latest()->get();
        return response()->json($attributes);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:255|unique:attributes,code',
            'type' => ['required', 'string', Rule::in(['select', 'text', 'number', 'color'])],
        ]);

        $attribute = Attribute::create($validated);

        return response()->json([
            'message' => 'Tạo thuộc tính thành công',
            'attribute' => $attribute->load('values'),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $attribute = Attribute::with('values')->findOrFail($id);
        return response()->json($attribute);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $attribute = Attribute::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'code' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('attributes', 'code')->ignore($attribute->id)],
            'type' => ['sometimes', 'required', 'string', Rule::in(['select', 'text', 'number', 'color'])],
        ]);

        $attribute->update($validated);

        return response()->json([
            'message' => 'Cập nhật thuộc tính thành công',
            'attribute' => $attribute->load('values'),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $attribute = Attribute::findOrFail($id);
        $attribute->delete();

        return response()->json([
            'message' => 'Xóa thuộc tính thành công',
        ]);
    }

    public function storeValue(Request $request, int $id): JsonResponse
    {
        $attribute = Attribute::findOrFail($id);

        $validated = $request->validate([
            'value' => 'required|string|max:255',
            'label' => 'nullable|string|max:255',
            'color_code' => 'nullable|string|max:50',
        ]);

        $value = $attribute->values()->create($validated);

        return response()->json([
            'message' => 'Thêm giá trị thuộc tính thành công',
            'attribute_value' => $value,
        ], 201);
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
