<?php

namespace App\Http\Requests\Tenant;

use App\Services\Tenant\SitePageService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveSitePageDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            'title' => ['sometimes', 'string', 'max:180'],
            'data' => ['required', 'array:content,root'],
            'data.content' => ['required', 'array', 'max:'.SitePageService::MAX_BLOCKS],
            'data.content.*' => ['required', 'array:type,props,id'],
            'data.content.*.type' => ['required', 'string', Rule::in(SitePageService::COMPONENT_TYPES)],
            'data.content.*.props' => ['required', 'array'],
            'data.content.*.id' => ['sometimes', 'string', 'max:120'],
            'data.root' => ['required', 'array:props'],
            'data.root.props' => ['sometimes', 'array'],
        ];
    }
}
