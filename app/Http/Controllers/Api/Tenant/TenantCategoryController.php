<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TenantCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if ($request->query('tree')) {
            $categories = Category::whereNull('parent_id')
                ->with(['media', 'children.media', 'children.children'])
                ->get();

            return response()->json($categories);
        }

        $query = Category::with(['parent', 'media']);

        if ($request->filled('search')) {
            $query->where('name', 'like', '%'.$request->search.'%');
        }

        $categories = $query->latest()->paginate($request->integer('per_page', 20));

        return response()->json($categories);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255|unique:categories,slug',
            'parent_id' => 'nullable|exists:categories,id',
            'media_id' => 'nullable|integer|exists:media,id',
        ]);

        // Only root categories carry a cover image.
        if (! empty($validated['parent_id']) && ! empty($validated['media_id'])) {
            return response()->json(['message' => 'Danh mục con không nhận ảnh.'], 422);
        }

        $slug = $validated['slug'] ?? Str::slug($validated['name']);

        $baseSlug = $slug;
        $counter = 1;
        while (Category::where('slug', $slug)->exists()) {
            $slug = "{$baseSlug}-{$counter}";
            $counter++;
        }

        $category = Category::create([
            'name' => $validated['name'],
            'slug' => $slug,
            'parent_id' => $validated['parent_id'] ?? null,
            'media_id' => $validated['media_id'] ?? null,
        ]);

        return response()->json([
            'message' => 'Tạo danh mục thành công',
            'category' => $category->load(['parent', 'media']),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $category = Category::with(['parent', 'media', 'children', 'products'])->findOrFail($id);

        return response()->json($category);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $category = Category::findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'slug' => ['nullable', 'string', 'max:255', Rule::unique('categories', 'slug')->ignore($category->id)],
            'parent_id' => [
                'nullable',
                Rule::notIn([$category->id]),
                'exists:categories,id',
            ],
            'media_id' => 'nullable|integer|exists:media,id',
        ]);

        $parentId = array_key_exists('parent_id', $validated) ? $validated['parent_id'] : $category->parent_id;
        $mediaId = array_key_exists('media_id', $validated) ? $validated['media_id'] : $category->media_id;

        if (! empty($parentId) && ! empty($mediaId)) {
            return response()->json(['message' => 'Danh mục con không nhận ảnh.'], 422);
        }

        if (isset($validated['name']) && empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['name']);
        }

        $category->update($validated);

        return response()->json([
            'message' => 'Cập nhật danh mục thành công',
            'category' => $category->load(['parent', 'media']),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $category = Category::findOrFail($id);

        Category::where('parent_id', $category->id)->update(['parent_id' => $category->parent_id]);
        $category->delete();

        return response()->json([
            'message' => 'Xóa danh mục thành công',
        ]);
    }
}
