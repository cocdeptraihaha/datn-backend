<?php

namespace App\Http\Requests\Tenant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCustomerAddressesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'address' => [
                Rule::requiredIf(fn (): bool => ! $this->exists('addresses')),
                'array',
            ],
            'address.street' => ['required_with:address', 'string'],
            'address.city' => ['required_with:address', 'string'],
            'address.district' => ['nullable', 'string'],
            'address.ward' => ['required_with:address', 'string'],
            'address.province_code' => ['nullable', 'integer'],
            'address.ward_code' => ['nullable', 'integer'],
            'addresses' => [
                Rule::requiredIf(fn (): bool => ! $this->exists('address') && ! $this->exists('addresses')),
                'array',
            ],
            'addresses.*' => ['array'],
            'addresses.*.id' => ['required', 'uuid'],
            'addresses.*.name' => ['required', 'string', 'max:255'],
            'addresses.*.phone' => [
                'required',
                'string',
                'max:32',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $phone = trim((string) $value);
                    $digits = preg_replace('/\D+/', '', $phone);

                    if ($phone === ''
                        || preg_match('/[^\d+\s().-]/', $phone)
                        || substr_count($phone, '+') > 1
                        || (str_contains($phone, '+') && ! str_starts_with($phone, '+'))
                        || strlen($digits) < 8
                        || strlen($digits) > 15) {
                        $fail('Số điện thoại không hợp lệ.');
                    }
                },
            ],
            'addresses.*.street' => ['required', 'string'],
            'addresses.*.city' => ['required', 'string'],
            'addresses.*.ward' => ['required', 'string'],
            'addresses.*.province_code' => ['nullable', 'integer'],
            'addresses.*.ward_code' => ['nullable', 'integer'],
            'addresses.*.is_default' => ['required', 'boolean'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if (! $this->exists('addresses') || ! is_array($this->input('addresses'))) {
                return;
            }

            $addresses = $this->input('addresses');

            if ($addresses === []) {
                return;
            }

            $defaults = collect($addresses)
                ->filter(fn ($address): bool => is_array($address)
                    && filter_var($address['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN))
                ->count();

            if ($defaults !== 1) {
                $validator->errors()->add('addresses', 'Phải có đúng một địa chỉ mặc định.');
            }

            $seenIds = [];

            foreach ($addresses as $index => $address) {
                if (! is_array($address)) {
                    continue;
                }

                $id = strtolower(trim((string) ($address['id'] ?? '')));

                if ($id === '') {
                    continue;
                }

                if (isset($seenIds[$id])) {
                    $validator->errors()->add('addresses.'.$index.'.id', 'ID địa chỉ bị trùng.');
                } else {
                    $seenIds[$id] = true;
                }
            }
        });
    }
}
