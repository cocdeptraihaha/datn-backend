<?php

namespace App\Http\Requests\Tenant;

use App\Models\InventoryMovement;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ListInventoryMovementsRequest extends FormRequest
{
    public const FILTER_TIMEZONE = 'Asia/Ho_Chi_Minh';

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:120'],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'variant_id' => ['nullable', 'integer', 'min:1'],
            'location_id' => ['nullable', 'integer', 'min:1'],
            'action_type' => ['nullable', 'string', Rule::in([...InventoryMovement::ACTION_TYPES, 'other'])],
            'from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1970-01-01', 'before_or_equal:2100-12-31'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1970-01-01', 'before_or_equal:2100-12-31', Rule::when($this->filled('from'), 'after_or_equal:from')],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->filled(['from', 'to']) || $validator->errors()->hasAny(['from', 'to'])) {
                    return;
                }

                $from = CarbonImmutable::parse($this->string('from')->toString(), self::FILTER_TIMEZONE);
                $to = CarbonImmutable::parse($this->string('to')->toString(), self::FILTER_TIMEZONE);
                if ($from->diffInDays($to) > 365) {
                    $validator->errors()->add('to', 'Khoảng thời gian tối đa là 366 ngày.');
                }
            },
        ];
    }
}
