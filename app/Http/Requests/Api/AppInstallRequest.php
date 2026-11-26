<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class AppInstallRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'client_id' => 'required|string|exists:apps,client_id',
            'client_secret' => 'required|string',
            'tenant_id' => 'required|exists:tenants,id',
        ];
    }
}
