<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreCategoryRequest;
use App\Http\Requests\Tenant\UpdateCategoryRequest;
use App\Http\Resources\CategoryResource;
use App\Http\Responses\ApiResponse;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TenantCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if ($request->query('tree')) {
            $categories = Category::whereNull('parent_id')
                ->with(['media', 'children.media', 'children.children'])
                ->get();

            return ApiResponse::collection(CategoryResource::collection($categories)->resolve());
        }

        $query = Category::with(['parent', 'media']);

        if ($request->filled('search')) {
            $query->where('name', 'like', '%'.$request->search.'%');
        }

        return ApiResponse::paginated(
            $query->latest()->paginate($request->integer('per_page', 20))
                ->through(fn (Category $category) => CategoryResource::make($category)->resolve()),
        );
    }

    public function store(StoreCategoryRequest $request): JsonResponse
    {
        $validated = $request->validated();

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

        return ApiResponse::entity(
            CategoryResource::make($category->load(['parent', 'media'])),
            'Tạo danh mục thành công',
            [],
            201,
        );
    }

    public function show(int $id): JsonResponse
    {
        $category = Category::with(['parent', 'media', 'children', 'products'])->findOrFail($id);

        return ApiResponse::item(CategoryResource::make($category));
    }

    public function update(UpdateCategoryRequest $request, int $id): JsonResponse
    {
        $category = Category::findOrFail($id);

        $validated = $request->validated();

        $parentId = array_key_exists('parent_id', $validated) ? $validated['parent_id'] : $category->parent_id;
        $mediaId = array_key_exists('media_id', $validated) ? $validated['media_id'] : $category->media_id;

        if (! empty($parentId) && ! empty($mediaId)) {
            return response()->json(['message' => 'Danh mục con không nhận ảnh.'], 422);
        }

        if (isset($validated['name']) && empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['name']);
        }

        $category->update($validated);

        return ApiResponse::entity(
            CategoryResource::make($category->load(['parent', 'media'])),
            'Cập nhật danh mục thành công',
        );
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
