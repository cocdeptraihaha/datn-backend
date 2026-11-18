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
        // Puck's Data type allows per-component/per-root `readOnly` maps, and
        // components that define slots emit a `zones` map next to `content`.
        $readOnly = static function (string $attribute, mixed $value, \Closure $fail): void {
            if (! is_array($value) && ! is_bool($value)) {
                $fail('Trường readOnly phải là object hoặc boolean.');
            }
        };

        $blockRules = [
            'required', 'array:type,props,id,readOnly',
        ];

        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            'title' => ['sometimes', 'string', 'max:180'],
            'data' => ['required', 'array:content,root,zones'],
            // `present` instead of `required`: an empty draft page has content = [].
            'data.content' => ['present', 'array', 'max:'.SitePageService::MAX_BLOCKS],
            'data.content.*' => $blockRules,
            'data.content.*.type' => ['required', 'string', Rule::in(SitePageService::COMPONENT_TYPES)],
            'data.content.*.props' => ['present', 'array'],
            'data.content.*.id' => ['sometimes', 'string', 'max:120'],
            'data.content.*.readOnly' => ['sometimes', $readOnly],
            'data.root' => ['required', 'array:props,readOnly'],
            'data.root.props' => ['sometimes', 'array'],
            'data.root.readOnly' => ['sometimes', $readOnly],
            'data.zones' => ['sometimes', 'array'],
            'data.zones.*' => ['present', 'array', 'max:'.SitePageService::MAX_BLOCKS],
            'data.zones.*.*' => $blockRules,
            'data.zones.*.*.type' => ['required', 'string', Rule::in(SitePageService::COMPONENT_TYPES)],
            'data.zones.*.*.props' => ['present', 'array'],
            'data.zones.*.*.id' => ['sometimes', 'string', 'max:120'],
            'data.zones.*.*.readOnly' => ['sometimes', $readOnly],
        ];
    }
}
