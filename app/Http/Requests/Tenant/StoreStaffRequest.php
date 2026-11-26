<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Rule unique nhắm vào bảng `users` ở connection central, nên phải
        // ghép tên connection vào trước tên bảng — đúng như bản gốc.
        $centralConnection = config('tenancy.database.central_connection', config('database.default'));

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique($centralConnection.'.users', 'email')],
            'password' => ['required', 'string', 'min:8'],
        ];
    }
}
