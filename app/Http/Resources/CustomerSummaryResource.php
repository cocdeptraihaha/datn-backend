<?php

namespace App\Http\Resources;

use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Bản rút gọn của Customer dùng khi được nhúng trong Order hoặc Review.
 * `password` không bao giờ được xuất hiện.
 *
 * Chỉ xuất những cột thực sự đã được load: các call site eager-load những tập
 * cột khác nhau (`customer:id,name` ở review, load đầy đủ ở order), nên nếu
 * liệt kê cứng mọi field thì payload sẽ chứa một loạt `null` không có thật.
 *
 * @mixin Customer
 */
class CustomerSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $attributes = $this->resource->getAttributes();

        $out = [];

        foreach ([
            'id',
            'customer_account_id',
            'name',
            'email',
            'phone',
            'gender',
            'default_address',
            'loyalty_points',
            'created_at',
            'updated_at',
        ] as $key) {
            if (array_key_exists($key, $attributes)) {
                $out[$key] = $this->{$key};
            }
        }

        return $out;
    }
}
