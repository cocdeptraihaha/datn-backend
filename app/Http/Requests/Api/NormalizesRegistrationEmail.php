<?php

namespace App\Http\Requests\Api;

use App\Models\User;
use Closure;

trait NormalizesRegistrationEmail
{
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => mb_strtolower(trim($email))]);
        }
    }

    protected function registrationEmailRules(): array
    {
        return [
            'bail',
            'required',
            'string',
            'email',
            'max:255',
            function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value)) {
                    return;
                }

                if (User::whereRaw('LOWER(TRIM(email)) = ?', [$value])->exists()) {
                    $fail(__('validation.unique', ['attribute' => 'email']));
                }
            },
        ];
    }
}
