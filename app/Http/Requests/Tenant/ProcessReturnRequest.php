<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class ProcessReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => 'required|string|max:255',
            'status' => 'nullable|in:pending,received,restocked',
            'image_media_ids' => 'sometimes|array|max:5',
            'image_media_ids.*' => 'integer|exists:media,id',
        ];
    }
}
