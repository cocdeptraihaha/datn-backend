<?php

return [
    /*
    | Số ngày dùng thử miễn phí trước khi gói tự chuyển sang trả phí hàng tháng.
    */
    'trial_days' => (int) env('SUBSCRIPTION_TRIAL_DAYS', 7),

    /*
    | Gói mặc định được chọn khi người dùng không truyền plan_id. Nếu slug này
    | không tồn tại, hệ thống dùng gói đang hoạt động rẻ nhất.
    */
    'default_plan_slug' => env('SUBSCRIPTION_DEFAULT_PLAN', 'starter'),

    /*
    | Tiền tệ hiển thị ở UI. Plans không lưu cột currency nên toàn hệ thống
    | dùng chung đơn vị này.
    */
    'currency' => env('SUBSCRIPTION_CURRENCY', 'USD'),
];
