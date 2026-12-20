<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class RequestRegisterOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'email' => 'required|string|email|max:255|unique:users',
        ];

        if ($this->exists('name') || $this->exists('password') || $this->exists('password_confirmation')) {
            $rules['name'] = 'required|string|max:255';
            $rules['password'] = 'required|string|min:8';
            $rules['password_confirmation'] = 'sometimes|same:password';
        }

        return $rules;
    }
}
