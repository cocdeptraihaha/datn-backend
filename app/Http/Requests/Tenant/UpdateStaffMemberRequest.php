<?php

namespace App\Http\Requests\Tenant;

use App\Support\StaffPermissionCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStaffMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'groups' => ['required', 'array', 'min:1'],
            'groups.*' => ['string', Rule::in(StaffPermissionCatalog::groupKeys())],

            'role' => ['prohibited'],
            'permissions' => ['prohibited'],
        ];
    }
}
