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

            // Chỉ nhận nhóm quyền đã khai báo. Các trường tự do như role hay
            // permissions bị từ chối thay vì bị bỏ qua im lặng.
            'role' => ['prohibited'],
            'permissions' => ['prohibited'],
        ];
    }
}
