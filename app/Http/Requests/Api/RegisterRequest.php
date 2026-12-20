<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    use NormalizesRegistrationEmail;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'email' => $this->registrationEmailRules(),
            'password' => 'required|string|min:8',
            'password_confirmation' => 'sometimes|same:password',
            'otp' => 'required|string|digits:6',
        ];
    }
}
