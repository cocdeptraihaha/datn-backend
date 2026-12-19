<?php

namespace App\Http\Requests\Tenant;

use App\Services\SitePage\SitePageService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateSitePageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'slug' => ['required', 'string', 'max:120'],
            'title' => ['required', 'string', 'max:180'],
            'page_type' => ['required', 'string', Rule::in(SitePageService::CREATABLE_PAGE_TYPES)],
        ];
    }
}
