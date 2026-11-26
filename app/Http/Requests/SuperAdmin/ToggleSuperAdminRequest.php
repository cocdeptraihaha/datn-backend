<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;

class ToggleSuperAdminRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Giữ nguyên: việc chặn tự thu quyền trả 422 (không phải 403), nên
            // nằm ở controller sau khi validate, không đưa vào authorize().
            'is_super_admin' => 'required|boolean',
        ];
    }
}
