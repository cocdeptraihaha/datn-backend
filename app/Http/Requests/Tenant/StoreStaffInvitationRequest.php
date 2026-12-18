<?php

namespace App\Http\Requests\Tenant;

use App\Support\StaffPermissionCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStaffInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'groups' => ['required', 'array', 'min:1'],
            'groups.*' => ['string', Rule::in(StaffPermissionCatalog::groupKeys())],

            'role' => ['prohibited'],
            'permissions' => ['prohibited'],
        ];
    }
}
