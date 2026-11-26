<?php

namespace App\Http\Requests\Tenant;

use App\Models\Location;
use Illuminate\Foundation\Http\FormRequest;

class UpdateLocationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        /** @var Location $location */
        $location = $this->route('location');

        return [
            'name' => 'sometimes|required|string|max:255',
            'code' => 'sometimes|required|string|max:255|unique:locations,code,'.$location->id,
            'address' => 'nullable|string',
            'province_id' => 'nullable|integer',
            'district_id' => 'nullable|integer',
            'is_fulfillment' => 'boolean',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
