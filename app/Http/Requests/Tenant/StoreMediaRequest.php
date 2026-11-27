<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;

class StoreMediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Site icon uploads are stricter: raster images only, 2 MiB cap. Every
        // other purpose keeps the original broader rule set.
        if ($this->input('purpose') === 'site_icon') {
            return [
                'purpose' => ['required', 'string', 'in:site_icon'],
                'file' => ['required', 'file', 'mimes:jpeg,jpg,png,webp', 'max:2048'],
                'alt_text' => ['nullable', 'string', 'max:255'],
            ];
        }

        return [
            'purpose' => ['nullable', 'string', 'in:site_icon'],
            'file' => 'required|file|mimes:jpeg,jpg,png,webp,mp4,svg|max:10240',
            'alt_text' => 'nullable|string|max:255',
        ];
    }
}
