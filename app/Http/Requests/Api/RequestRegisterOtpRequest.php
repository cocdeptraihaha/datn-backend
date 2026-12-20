<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class RequestRegisterOtpRequest extends FormRequest
{
    use NormalizesRegistrationEmail;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'email' => $this->registrationEmailRules(),
        ];

        if ($this->exists('name') || $this->exists('password') || $this->exists('password_confirmation')) {
            $rules['name'] = 'required|string|max:255';
            $rules['password'] = 'required|string|min:8';
            $rules['password_confirmation'] = 'sometimes|same:password';
        }

        return $rules;
    }
}
