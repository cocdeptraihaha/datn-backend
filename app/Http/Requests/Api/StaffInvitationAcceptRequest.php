<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class StaffInvitationAcceptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8'],
            'password_confirmation' => ['nullable', 'string'],

            // Việc chấp nhận không được tự chọn vai trò hay quyền.
            'role' => ['prohibited'],
            'permissions' => ['prohibited'],
            'groups' => ['prohibited'],
        ];
    }
}
