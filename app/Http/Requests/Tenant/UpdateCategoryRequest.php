<?php

namespace App\Http\Requests\Tenant;

use App\Models\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Route tham số là `{category}` nhưng chữ ký controller dùng `int $id`,
        // nên không có implicit binding: phải tự resolve theo route param.
        $category = Category::findOrFail($this->route('category'));

        return [
            'name' => 'sometimes|required|string|max:255',
            'slug' => ['nullable', 'string', 'max:255', Rule::unique('categories', 'slug')->ignore($category->id)],
            'parent_id' => [
                'nullable',
                Rule::notIn([$category->id]),
                'exists:categories,id',
            ],
            'media_id' => 'nullable|integer|exists:media,id',
        ];
    }
}
