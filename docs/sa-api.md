# Super Admin Portal — Backend API Handoff (CommandCode backend worker)

Cập nhật: 2026-12-17. Backend only. Mọi endpoint dưới đây nằm trên **platform host**
`config('tenancy.platform_domain')` (mặc định `platform.localhost`) và có prefix
`/api/superadmin` (trừ webhook SePay SaaS và API merchant đã ghi rõ).

## Quy ước chung

- Auth: `Authorization: Bearer <sanctum token>` của tài khoản nền tảng.
- Legacy `users.is_super_admin = true` (chưa có `platform_role`) giữ toàn quyền.
  Tài khoản có `platform_role` dùng RBAC trong `config/platform_rbac.php`.
- Mọi API mới dùng envelope quen thuộc `ApiResponse`: `{data, meta?}` hoặc
  `{message?, data, meta?}`. Lỗi validation 422, thiếu quyền 403, chưa đăng nhập 401.
- Quyền hạn (permission) được kiểm ở middleware `platform.permission:<permission>`.
  Thiếu quyền trả 403 `{message, required_permission}` và ghi audit `status=denied`.
- `GET /api/superadmin/access-context` trả vai trò + permission hiện tại của actor.
- Audit log chỉ ghi (append-only), không có API sửa/xóa. Trường nhạy cảm
  (`password`, `token`, `secret`, `key`, `account_number`, ...) bị che `********`.

### Vai trò mặc định

| Role | Quyền tóm tắt |
|---|---|
| `super_admin` | `*` (tương thích `is_super_admin`) |
| `platform_admin` | Toàn bộ trừ `roles.manage` |
| `platform_viewer` | Toàn bộ quyền `*.view` (chỉ đọc) |
| `platform_finance` | `platform.view`, `tenants.view`, `subscriptions.view`, `billing.*` |
| `platform_ops` | `platform.view`, `tenants.view`, `operations.view/manage`, `tickets.view/manage`, `announcements.view/manage`, `settings.view/manage`, `system.health.view` |
| `platform_support` | `platform.view`, `tenants.view`, `users.view`, `tickets.view/manage` |

`platform_role` gán qua `PUT /api/superadmin/users/{id}/platform-role`.
Không tự đổi vai trò mình, không cấp quyền vượt quyền actor, không thu hồi
`super_admin` cuối cùng. `platform_role: null` có nghĩa gỡ sạch quyền nền tảng
(cả `is_super_admin=false`). `PUT /users/{id}/super-admin` `{is_super_admin:false}`
cũng gỡ cả `platform_role` và `is_super_admin`. Không thể khóa/hạ super admin đang
hoạt động cuối cùng qua API hay Eloquent trực tiếp.

`UserResource` (login, `/auth/me`, `/users`, user detail) luôn trả:
- `is_super_admin`: true chỉ khi quyền hiệu lực là super admin.
- `is_platform_user`: true với legacy `is_super_admin` hoặc tài khoản có `platform_role`.
- `platform_role`: role hiệu lực (`super_admin`, `platform_admin`, `platform_viewer`, ... hoặc `null`).
Quyền và trạng thái được đọc lại từ DB mỗi request nên đổi vai trò/khóa/trạng thái
có hiệu lực ngay với token/session hiện hữu. Tài khoản bị khóa bị chặn trên mọi API nền tảng.

## A · Quản trị cốt lõi

### A1 Phân quyền
- `GET /access-context` → `{data: {role, permissions, is_super_admin, user}}`
- `GET /roles` → danh sách role + permission từ config
- `PUT /users/{user}/platform-role` `{platform_role, reason?}` (permission `roles.manage`)

### A2 Users / Security
- `GET /users` (giữ nguyên shape cũ), filter thêm `locked`, `platform_role`
- `GET /users/{user}` → chi tiết + memberships + sessions + security state
- `PUT /users/{user}/lock` `{reason}` (required) → xóa toàn bộ token hiện có
- `POST /users/{user}/unlock`
- `GET /users/{user}/sessions` → danh sách token (id, name, last_used_at, created_at)
- `DELETE /users/{user}/sessions` → thu hồi toàn bộ
- `DELETE /users/{user}/sessions/{tokenId}` → thu hồi 1 phiên
- `GET /security/login-attempts?email&outcome&from&to&page&per_page`
- Login `POST /api/auth/login`: tài khoản bị khóa trả 403
  `{message, code: "account_locked"}` và ghi `platform_login_attempts`.

### A3 Tenants
- `GET /tenants` (shape cũ; filter thêm `plan_id`, `subscription_status`,
  `from`, `to`, `locked` alias `suspended`)
- `GET /tenants/export` → CSV (xem C3)
- `POST /tenants` `{store_name, slug, owner_user_id|owner_email, plan_id?, status?: active}`
  → tạo shop qua luồng pool/fallback chung, gán 1 owner, gán subscription nếu có
  `plan_id`, dùng mẫu mặc định. Trả `201` kèm `meta.store_url` dùng cùng helper với
  `POST /api/auth/stores` (scheme/cổng từ `FRONTEND_URL` + domain thực tế của tenant).
- `GET /tenants/{id}` (shape cũ + `meta.tenants?` không đổi; bổ sung trong `data`:
  domains, subscriptions, status_history, owner, usage, flags khi có)
- `PUT /tenants/{id}/status` `{status: active|suspended, reason?, suspension_until?}` (giữ message cũ).
  `suspension_until` phải ở tương lai; khi đến hạn, `php artisan tenants:lift-expired-suspensions`
  tự mở lại idempotent (command chạy mỗi phút theo scheduler). Shop suspended không có
  `suspension_until` vẫn bị khóa đến khi admin mở.
- `GET /tenants/{id}/status-history`
- `GET /tenants/{id}/domains`
- `POST /domains/{domain}/verify`, `POST /domains/{domain}/check-ssl`,
  `DELETE /domains/{id}`, `GET /domains`
- `GET /tenants/{id}/transfer-owner/preview?target_user_id=`
- `POST /tenants/{id}/transfer-owner` `{target_user_id, confirm: true, reason}`
- `GET /tenants/{id}/usage`, `PUT /tenants/{id}/limits` `{limits:{max_products?,max_staff?,max_storage_mb?,max_domains?,max_database_mb?}, reason?}` (chấp nhận cả alias `products`, `staff`, `storage_mb`, `domains`, `database_mb`). Trả `data.report = {usage, limits, exceeded, sources:{database_mb}, database_mb_is_estimate}`.
  `database_mb` là số đo thật trên PostgreSQL (tổng `pg_total_relation_size` của các bảng trong schema tenant, dùng tham số bind + `format('%I.%I')`); trên SQLite/flat test DB là ước lượng và được đánh dấu `sources.database_mb="estimate"`, `database_mb_is_estimate=true`. PostgreSQL lỗi đo → `sources.database_mb="unavailable"`, `database_mb=0` (không bịa actual).
- `GET /tenants/{id}/feature-flags`, `PUT /tenants/{id}/feature-flags` `{overrides:{key: bool}, reason?}`

Khóa shop (`suspended`): storefront từ chối ghi giỏ/checkout (423 `code: tenant_suspended`),
merchant admin từ chối mọi request ghi (trừ gửi ticket hỗ trợ), dữ liệu và lịch sử giữ nguyên.
Merchant admin `GET /api/admin/access-context` trả thêm `tenant_status`,
`suspended_at`, `suspension_reason`, `support_email`, `can_write` khi shop bị khóa.

Storefront (tenant host):
- `GET /api/storefront-status` → `{tenant, tenant_id, status, open_for_sales, notice}`;
  khi suspended `notice = {code: "tenant_suspended", message, suspended: true,
  suspended_at, suspension_until, support_email}` — **không** trả lý do tạm dừng nội bộ.
- `GET /api/shop-info` và `GET /api/tenant-info` giữ shape cũ, thêm `status` thực và
  `open_for_sales:false` + `notice` (cùng shape trên, không có `reason`/`suspension_reason`)
  khi shop suspended.
- Đọc catalog vẫn hoạt động; `POST /api/cart/items`, cập nhật/xoá giỏ,
  `POST /api/checkout/quote`, `POST /api/checkout` trả 423 `code: tenant_suspended`.
- Callback thanh toán vẫn được nhận khi shop suspended:
  `POST /api/webhooks/sepay-bank-hub`, `POST /api/checkout/sepay-bank-hub/simulate`
  không bị chặn bởi middleware tạm dừng bán.

Merchant admin (host root, auth merchant + tenant context):
- `GET /api/admin/access-context` yêu cầu tài khoản là thành viên của cửa hàng.
- `GET /api/admin/subscription` → gói hiệu lực của shop hiện tại `{subscription, status}` kèm trạng thái nhắc gia hạn (xem A4)
- `GET /api/admin/feature-flags` → `{flags: {key: bool}}` theo thứ tự ưu tiên override > gói > mặc định
- `GET /api/admin/announcements` → thông báo đã phát cho shop
- `GET|POST /api/admin/support-tickets`, `GET /api/admin/support-tickets/{id}`,
  `POST /api/admin/support-tickets/{id}/messages` (cần quyền `orders.view`; owner/admin luôn có)
- `GET /api/admin/support-tickets` khi shop suspended vẫn gửi ticket được (path ngoại lệ của middleware).

### A4 Plans / Subscriptions
- `GET|POST|PUT|DELETE /plans` (giữ nguyên shape; `GET /plans?extended=1` thêm
  `trial_days`). Validation thêm `trial_days` (int ≥0). Plan đã có subscription
  lịch sử sẽ soft-delete, không xóa lịch sử.
- `GET /subscriptions` (shape cũ; filter thêm `tenant_id`, `from`, `to`)
- `GET /tenants/{id}/subscriptions` → lịch sử subscription của shop
- `POST /tenants/{id}/subscription` `{plan_id, status?, ends_at?, trial_ends_at?, reason?, idempotency_key?}`
  → một gói hiệu lực trên mỗi shop; gửi lặp cùng `idempotency_key` trả lại bản cũ.
  Gói cũ bị `cancelled`; gói hiệu lực hết hạn bị coi là không hiệu lực.
- `GET /subscriptions/{id}/renew-preview` (quyền `subscriptions.manage`, chỉ đọc) → trả
  `data: {billing_start, billing_end, amount, preview_token, invoices:[{id, invoice_number,
  amount, billing_start, billing_end}]}`. Kỳ mới tính từ `max(now, ends_at)` và chu kỳ gói
  (month/year không tràn). `invoices` là các hoá đơn `pending` có `expires_at > now`, `kind=renewal`, cùng tenant,
  subscription và plan, có đủ `billing_start`/`billing_end` với `start < end` và nằm trọn
  trong kỳ mới (biên bao gồm), sắp theo `id`. `preview_token` là token xác nhận tất định
  phủ subscription id/`ends_at`, ngày kỳ mới, giá và danh sách ứng viên.
- `POST /subscriptions/{id}/renew` `{idempotency_key?, preview_token?}` → gia hạn thêm 1 chu kỳ,
  phát hành hóa đơn pending sandbox rồi thanh toán xác thực sandbox. Khi có hoá đơn ứng viên
  như trên, bắt buộc gửi đúng `preview_token`; thiếu token trả `409` `code:
  renewal_preview_required`, token lệch trả `409` `code: renewal_preview_stale` (cần tải lại
  preview và xác nhận lại), cả hai không ghi gì. Không có ứng viên thì giữ hành vi cũ khi
  không gửi token. Replay idempotent được kiểm trước và kiểm lại sau khi khoá subscription.
  Sau khi thanh toán thành công, trong cùng transaction, các hoá đơn ứng viên bị huỷ qua
  `cancelInvoice` (audit `invoice.cancelled`) và ghi audit `subscription.renewed` kèm id
  subscription, hoá đơn mới, giao dịch và các hoá đơn đã huỷ. Thiết lập `renewal_reminders_enabled` giữ nguyên.
- `POST /subscriptions/{id}/cancel` `{reason?}`
- `POST /subscriptions/{id}/expire` `{reason?}`

Merchant subscription / multi-shop:
- `GET /api/subscription` giữ các key cũ và thêm `can_provision_new_store` (có gói
  **chưa gắn** còn hiệu lực để cấp shop mới hay không).
- `POST /api/subscription/trial`: chỉ tạo một gói chưa gắn (tenant_id null), dùng thử 1 lần/tài khoản.
  Hết dùng thử (dù đã gắn shop hay chưa): gói chuyển `expired`, không cấp lại dùng thử, không tự kích hoạt
  gói trả phí hay tạo hoá đơn; UI hướng dẫn chủ shop đã có shop mua/gia hạn qua hoá đơn trong quản trị
  hoặc liên hệ hỗ trợ nền tảng khi chưa có shop.
- `POST /api/subscription/subscribe`: giữ route có xác thực nhưng luôn trả `422` `code: subscription_requires_store`,
  không kích hoạt gói trả phí trực tiếp và không tạo gói chưa gắn. Merchant mới tạo shop bằng dùng thử;
  gói trả phí chỉ mua/gia hạn qua hoá đơn `/api/subscription/invoices` sau khi shop đã tồn tại. Gói active
  hiện có giữ nguyên; shop kế tiếp vẫn cần một gói chưa gắn còn hiệu lực (`can_provision_new_store`).
- `POST /api/auth/stores`: yêu cầu gói chưa gắn còn hiệu lực (`can_provision_new_store`);
  khi tạo shop, gói đó được gắn tường minh vào đúng shop mới. Shop B không bao giờ
  dùng/mượn/gia hạn gói của shop A; nếu không có gói chưa gắn trả 402
  `code: subscription_required` và không tạo shop. Trả `201` với envelope
  `{message: "Store created successfully.", data: TenantResource, meta: {store_url: url}}`;
  `data.id` là tenant id thực (kể cả tenant lấy từ pool) và `meta.store_url` ghép
  scheme/cổng từ `FRONTEND_URL` với domain thực tế của tenant, không lấy Host request:
  local `http://<slug>.localhost:3000`, public `https://<slug>.tenantify.id.vn`
  (kể cả khi `FRONTEND_URL` mặc định localhost nhưng root domain public).
  `domain` là nhãn DNS chữ thường ASCII `[a-z0-9]` kèm gạch ngang ở giữa, dài 3–63,
  không `_` hay gạch ở đầu/cuối; `store_id` giữ rule cũ (`alpha_dash`, 3–100). Domain
  không hợp lệ trả 422 trước khi cấp tenant/claim pool.
- Hết dùng thử (dù đã gắn shop hay chưa): chuyển `expired`, **không tự chuyển sang trả phí**,
  không tự tạo hoá đơn hay cấp chu kỳ miễn phí. Chủ shop mua hoặc gia hạn gói trả phí qua hoá đơn
  trong quản trị; thanh toán sandbox hợp lệ mới kích hoạt/gia hạn (kể cả cùng gói trước khi hết dùng thử).
  Gói trả phí hết kỳ: chuyển `expired`, **không tự gia hạn**, không tự tạo/đánh dấu hoá
  đơn đã trả. `php artisan subscriptions:process` xử lý theo thời gian.
- `GET /api/admin/subscription` → gói hiệu lực của đúng shop trong `X-Tenant-Id`:
  `{subscription, status, renewal_reminders_enabled, can_manage_renewal_reminders, renewal_reminder}`
  (hết hạn/không có → `subscription: null, status: "none"`, `renewal_reminders_enabled: false`).
  `renewal_reminder` chỉ trả cho owner và gói hiệu lực: `{days_left, milestone_days, ends_at}` hoặc `null`.
- `PATCH /api/admin/subscription/renewal-reminders` (middleware `tenant.role:owner`) body
  `{renewal_reminders_enabled: bool, subscription_id: int}` → bật/tắt nhắc gia hạn cho đúng gói trả phí
  đang hoạt động của shop hiện tại; trả lại cùng shape state của `GET /api/admin/subscription`.
  `subscription_id` không thuộc shop hoặc gói không đủ điều kiện (không phải gói active trả phí hiệu lực
  của shop, interval month/year, giá > 0, chưa có gói mới hơn) trả 422 `subscription_id`.

### A5 Dashboard
- `GET /dashboard` (shape cũ giữ nguyên khi không có query mở rộng)
- `GET /dashboard?extended=1&from=YYYY-MM-DD&to=YYYY-MM-DD` bổ sung:
  `metrics.new_tenants_in_period`, `metrics.new_users_in_period`, `period`, `subscription_status` (trialing/expired/active/cancelled), `growth`,
  `alerts`, `support`, `commerce` (`available`, `orders`, `gmv`, `aov`, `partial`),
  `data_quality`.
- `active_tenants` = shop status `active`; `total_tenants` = assigned
  (`active` + `suspended`); trial/expired là trạng thái đăng ký.

### A6 Settings
- `GET /settings` → Trả về email hỗ trợ và trạng thái bảo trì.
- `PUT /settings` `{settings:{key: value}, reason?}` → validate theo schema, ghi lịch sử
- `GET /settings/history` → Chỉ trả về lịch sử của các khóa đang hoạt động.
- `POST /settings/history/{id}/restore`
- Keys: `platform.support_email`, `platform.maintenance`
  (`{enabled, scopes: ["storefront","merchant_admin"], message}`).

## B · Vận hành sản phẩm

### B1 Billing (sandbox SePay SaaS)
- `GET /invoices` (shape cũ), `GET /invoices/{id}`, `GET /invoices/{id}/pdf` (binary PDF,
  currency fallback VND, đánh dấu sandbox, font DejaVu Sans), `POST /invoices/{id}/pay`
  `{idempotency_key?, amount?, reference?, environment?}` (sandbox, ghi `saas_transactions.gateway=sepay_sandbox`,
  `environment=sandbox`, mặc định `amount=invoice.amount`, `reference=invoice.invoice_number`,
  `environment=sandbox`), `POST /invoices/{id}/refund` `{amount, reason?, idempotency_key?}`,
  `GET /invoices/{id}/reconcile`, `GET /invoices/{id}/payment-instructions`
- `POST /invoices/{id}/cancel` (body rỗng, quyền `billing.manage`): chỉ hoá đơn `pending` có `expires_at > now` (kể cả hoá đơn đã bị superseded) được huỷ sang `cancelled`; hoá đơn hết hạn, thiếu hạn hoặc trạng thái khác trả 422. Không xoá hoá đơn, không đổi subscription, ghi audit `invoice.cancelled`. Danh sách merchant/Super Admin lọc được `status=cancelled`; hoá đơn `cancelled` không có hướng dẫn thanh toán, không thanh toán/mô phỏng và không được ghi nhận thanh toán đến muộn.
- `POST /invoices` `{tenant_id, plan_id?, amount?, coupon_code?, subscription_id?, notes?, billing_start?, billing_end?, expires_at?}`
  → tạo hóa đơn pending (`expires_at` mặc định now + `platform.billing.invoice_expiry_minutes`, 15 phút theo `PLATFORM_INVOICE_EXPIRY_MINUTES`; thời hạn chỉ áp dụng hoá đơn mới, hạn hợp lệ được chỉ định rõ vẫn giữ nguyên),
  áp coupon (kiểm hạn mức, hiệu lực, tăng redeemed_count).
- `GET /transactions`, `GET /transactions/{id}`, `GET /billing/reconciliation?status=open|resolved`
- `GET|POST|PUT|DELETE /coupons` (`code`, `discount_type: percent|fixed`, `value`,
  `max_redemptions`, `max_redemptions_per_tenant`, `plan_id`, `billing_interval: month|year`,
  `starts_at`, `expires_at`, `is_active`)

Xác thực thanh toán SaaS đến (áp cho `POST /invoices/{id}/pay`, sandbox events, webhook):
- Bắt buộc: `environment` phải là `sandbox` và cấu hình `services.sepay_saas.environment=sandbox`;
  hoá đơn phải `pending`, có `expires_at` và chưa hết hạn; `reference` phải khớp
  `invoice_number`; `amount` phải khớp đúng `invoice.amount` (so cents). Nếu hóa đơn gắn
  subscription: subscription không được `cancelled`, `plan_id` phải khớp và không có
  subscription active/trialing mới hơn cùng shop (superseded).
- Thiếu/sai bất kỳ điều kiện nào → hoá đơn **vẫn pending/unpaid**, trả 422 (pay endpoint)
  hoặc outcome lỗi (gateway), ghi `saas_payment_reconciliations` status `open` với issue:
  `underpaid`, `overpaid`, `amount_missing`, `reference_missing`, `reference_mismatch`,
  `expired`, `expiry_missing`, `environment_invalid`, `environment_unconfigured`,
  `state_invalid`, `subscription_cancelled`, `plan_superseded`, `subscription_invalid`,
  `plan_invalid`, `tenant_invalid`.
- Merchant `plan_change` chịu thêm kiểm tra `source_subscription_id` như mục A4.
- `GET /invoices/{id}/reconcile` trả `status`: `awaiting_payment`, `needs_reconciliation`,
  `matched`, `mismatch`, `not_payable` + `transactions` + `reconciliation_cases`.
- `POST /billing/sepay-sandbox/events` (superadmin, permission `billing.manage`) và webhook công khai
  `POST /api/webhooks/sepay-saas`:
  - Header webhook `X-SePay-Signature: hex(hmac_sha256(rawBody, services.sepay_saas.webhook_secret))`.
  - Payload JSON: `{event_id, type, data: {invoice_id?, reference, amount, environment: "sandbox", transaction_id?}}`.
    `type` thanh toán: `invoice.paid | payment.succeeded | invoice.payment_succeeded`; hoàn:
    `invoice.refunded | refund.succeeded`. `reference` = `invoice_number`.
  - Idempotent theo `(provider, event_id)`; duplicate trả outcome `duplicate`. Thanh toán lặp
    trả `duplicate_payment`/`out_of_order_ignored`. Hoàn trước khi trả `out_of_order_unpaid`.
    Sai thứ tự/under/over không ghi tiền, không gia hạn, ghi reconciliation.
  - Fail closed 503: webhook thiếu secret (`code: webhook_not_configured`) hoặc cấu hình
    environment khác `sandbox` (`code: billing_unconfigured`); sandbox events cũng 503 nếu
    environment không phải sandbox.

Hướng dẫn thanh toán sandbox VietQR:
- Cấu hình `platform.billing.vietqr`: `base_url`, `template`, `bank_bin`, `bank_name`,
  `account_number`, `account_holder` (env `PLATFORM_SAAS_BANK_*`). Thiếu cấu hình →
  endpoint payment-instructions trả 503 `code: payment_instructions_unconfigured`, không có QR giả.
- `GET /invoices/{id}/payment-instructions` (superadmin `billing.view`) và
  `GET /api/subscription/invoices/{id}/payment-instructions` (merchant chủ/admin của shop) →
  `{environment:"sandbox", amount, currency, reference, expires_at, qr_url, bank:{...}, transfer_content, note}`.
  `qr_url` dạng `https://img.vietqr.io/image/{bank_bin}-{account_number}-compact2.png?amount=...&addInfo={invoice_number}&accountName=...`.
- Hoá đơn đã trả/hết hạn → 422; hoá đơn pending khi show invoice có
  `payment_instructions_available` true/false, không fake khi chưa cấu hình.

Merchant invoice endpoints (host root, auth merchant; `/api/subscription/invoices`):
- `GET /api/subscription/invoices?tenant_id&plan_id&status&page&per_page` (`status`: paid|pending|failed|cancelled|expired|active)
  → hoá đơn các shop user là owner/admin, scope theo tenant user quản lý (`tenant_id` ngoài quyền bị bỏ qua),
  mới nhất trước (`id` giảm dần), `meta.total` theo bộ lọc; không truyền `status` trả tất cả (giữ tương thích).
  `plan_id` tuỳ chọn lọc trong phạm vi tenant đã được uỷ quyền (dùng tìm lần thanh toán mới nhất).
  Bộ lọc và trường `status` trả về dùng chung `PlatformInvoice::effectiveStatus` (chỉ tính khi đọc, không ghi lại cột `status` lưu):
  `status=active` gồm hoá đơn `paid` (kể cả đã quá `expires_at`) và hoá đơn `pending` chưa quá hạn
  (`expires_at` null hoặc `> now`); `status=expired` gồm hoá đơn lưu `status=expired` và hoá đơn `pending`
  có `expires_at <= now` (mọi `kind`, kể cả legacy `manual`/`plan_change`); `status=pending` gồm hoá đơn
  `pending` có `expires_at` null hoặc `> now`; `paid|failed|cancelled` lọc theo cột `status` lưu.
  Hoá đơn `pending` đã quá hạn hiển thị `status=expired` trong danh sách/chi tiết nhưng dữ liệu lưu vẫn `pending`. Superadmin cũng dùng trạng thái hiệu lực này, trả `expires_at` và `refunded_amount` trong danh sách, và hỗ trợ lọc `expired`.
- `POST /api/subscription/invoices` `{tenant_id?, plan_id, renewal_subscription_id?, coupon_code?, notes?, idempotency_key?}`:
  - `plan_id` **bắt buộc** và phải là gói `is_active=1`, chưa xoá. Giá, `subtotal`, chu kỳ
    (`billing_start`/`billing_end` theo `interval` month|year) và `expires_at` do server suy ra từ gói;
    client gửi `amount` hoặc `expires_at` bị **422** (`prohibited`). `expires_at` là now +
    `platform.billing.invoice_expiry_minutes` (mặc định 15 phút) cho cả `plan_change` và `renewal` mới.
  - `renewal_subscription_id?`: id gói hiệu lực (active/trialing còn hạn) đúng `plan_id` của tenant;
    sai hoặc không còn là gói hiệu lực trả 422 `renewal_subscription_id`.
  - Tenant phải do user làm owner và đang `assigned` (active/suspended); nếu không 403/404.
  - Coupon phải khớp `plan_id`, `billing_interval`, còn hạn/lượt dùng (global + per-tenant
    `max_redemptions_per_tenant`); sai trả 422 `coupon_code`.
  - `idempotency_key`: gửi lại cùng tenant+plan trả lại đúng hoá đơn cũ (HTTP 200, không tạo
    trùng); tái dùng key cho tenant/plan khác trả 422 `idempotency_key`.
  - Server xác định `kind`:
    * `renewal`: shop có gói hiệu lực cùng `plan_id`; `subscription_id = source_subscription_id
      = gói hiệu lực`, billing period bắt đầu từ `ends_at` (hoặc now).
    * `plan_change`: mua gói mới/khác; `subscription_id = null`, `source_subscription_id = id
      subscription mới nhất của shop lúc tạo.
  - Gửi lại yêu cầu renewal khi đã có hoá đơn `pending`, `kind=renewal` dùng lại được (cùng tenant,
    plan, subscription và kỳ `billing_start`/`billing_end`, `expires_at > now`) trả **HTTP 200** đúng hoá
    đơn cũ, không tạo trùng và **không cộng thêm hạn/gia hạn subscription** (`ends_at` giữ nguyên).
    Không có hoá đơn dùng lại được thì trả **HTTP 201** hoá đơn pending sandbox mới với `expires_at` =
    now + `platform.billing.invoice_expiry_minutes` (mặc định 15 phút; chưa ghi nhận thanh toán).
- `GET /api/subscription/invoices/{invoice}` → trạng thái + `kind`, `subscription_id`,
  `source_subscription_id`, `payment_instructions`/`payment_instructions_available`/
  `payment_instructions_reason` (`unconfigured`|`not_payable`) + `reconciliation`.
- `GET /api/subscription/invoices/{invoice}/payment-instructions` → như trên, 503 fail closed nếu thiếu cấu hình.

Thanh toán merchant invoice (`POST /api/webhooks/sepay-saas`, sandbox events, hoặc admin `/pay`):
- `renewal`: gia hạn gói hiệu lực đúng 1 chu kỳ, đặt `renewed_at`; bị chặn nếu gói đã
  `cancelled`, đổi plan, hoặc có subscription mới hơn (`subscription_cancelled`/`plan_superseded`).
- `plan_change`: sau khi thanh toán xác thực, gọi `SubscriptionManager::assign` để tạo gói
  mua **đúng một lần**: huỷ gói hiệu lực cũ, tạo gói active theo đúng billing period của hoá
  đơn, gắn `invoice.subscription_id = gói mới`, đặt `renewed_at`. Gửi lặp event/idempotency
  trả `duplicate_payment`/`duplicate` và không tạo gói hay gia hạn lần nữa.
- Stale/superseded: nếu shop đã có subscription mới hơn `source_subscription_id`, đã đổi
  sang plan khác (hoặc plan đích đã active), hoặc subscription bị huỷ/đổi plan → trả
  `plan_superseded`/`subscription_cancelled`, hoá đơn vẫn `pending/unpaid`, ghi reconciliation,
  không đổi gói hiện tại. `kind=manual` (hoá đơn admin tạo) không tự đổi gói.
- Tenant binding khi thanh toán: tenant phải tồn tại và `active|suspended`, nếu không
  outcome `tenant_invalid`, không ghi tiền.

- Không có endpoint thật nào gọi cổng thanh toán thật. Mọi bản ghi có `environment=sandbox`.

### B2 Domains
- Với tên miền tùy chỉnh đang chờ xác minh, gọi `POST /domains/{domain}/verify`. Bản ghi
  (TXT `_tenantify-verify.<domain>` = `verification_token`) mới được thêm vào bảng
  domain định tuyến. Trùng domain giữa 2 shop bị 422. SSL: `ssl_status` + `ssl_error`.

### B3 Mẫu dùng khi khởi tạo cửa hàng
- Template `data` dạng `{pages:[{slug,title,page_type,data}]}` hoặc 1 page home.
- Hệ thống kiểm tra `puck_templates.required_plan_id` khi áp dụng mẫu.
  - Khi áp dụng/seed vào shop: gói hiệu lực của shop (`SubscriptionManager::effective`, chưa
    hết hạn) phải đáp ứng `required_plan_id` và entitlement component; không đủ → không ghi
    bất kỳ trang nào, nội dung đã xuất bản giữ nguyên. Shop mới chưa đủ gói → job seed fallback
    dùng bộ trang an toàn (`TenantSitePageSeeder`), không dùng template Pro.
- Component registry: khi có bản ghi `puck_components`, lưu trang chứa component
  `is_enabled=false` hoặc `is_premium=true` khi shop không có quyền
  (`features` gói chứa `premium_components` hoặc `component:<key>`) bị 422 tại API
  `PUT /api/admin/site-pages/{slug}/draft` và publish.

### B4 Payment Monitoring
- `GET /payment-monitoring` → tổng hợp theo shop (kết nối Bank Hub không lộ secret,
  số liệu giao dịch sandbox, lỗi webhook, reconciliation mở)
- `GET /payment-monitoring/{tenantId}` → chi tiết, payload đã che thông tin nhạy cảm.
- Không có endpoint sửa tài khoản nhận tiền của shop.

### B5 Support Tickets / Announcements
- Superadmin: `GET /support-tickets`, `GET /support-tickets/{id}`,
  `POST /support-tickets/{id}/assign` `{assigned_to}`, `POST /support-tickets/{id}/messages` `{body, is_internal?}`,
  `POST /support-tickets/{id}/close`, `POST /support-tickets/{id}/reopen`
- Merchant (auth merchant, tenant context): `GET /api/admin/support-tickets`,
  `POST /api/admin/support-tickets` `{subject, body, category?, priority?}`,
  `GET /api/admin/support-tickets/{id}`, `POST /api/admin/support-tickets/{id}/messages` `{body}`
  (vẫn gửi được khi shop suspended).
- Announcements: `GET|POST /announcements`, `GET /announcements/{id}`,
  `POST /announcements/{id}/publish`, `POST /announcements/{id}/revoke`; body
  `{title, body, audience_type: all|tenants|plan, audience_ids?, channel: in_app|email_simulated, scheduled_at?}`.
  Thông báo có `scheduled_at` được lưu `status=scheduled`; command
  `php artisan announcements:publish-due` (scheduler mỗi phút) tự phát khi đến lịch,
  tạo delivery unique `(announcement_id, tenant_id)` nên chạy lại không gửi trùng.
- Merchant: `GET /api/admin/announcements` (thông báo đã phát cho shop).

### B6 Ownership Transfer
- Preview trả tác động: owner cũ bị hạ xuống `admin`, owner mới lên `owner`,
  subscription hiện có của shop đổi `user_id`, các shop khác không đổi.

## C · Tài nguyên, phân tích, thao tác nhạy cảm

### C1 Quotas / Feature Flags
- `GET /resources`, `GET /resources/{tenantId}`, `GET /tenants/{id}/usage` → usage + limits hiệu lực;
  `report.sources.database_mb` = `actual` (PostgreSQL schema thật) | `estimate` (SQLite/flat) |
  `unavailable` (không đo được), kèm `database_mb_is_estimate`.
- Merchant: `GET /api/admin/feature-flags` → map `{flag_key: bool}` cho shop hiện tại.
- Thứ tự ưu tiên: tenant override > plan feature (`features[key]` hoặc phần tử
  `key`/`feature:key`) > global `default_enabled` (nếu flag active).
- Quota (products, staff, storage, domains) chặn **ghi thật** ở API khi vượt giới hạn (422
  `{message, errors}` với key lần lượt `products`, `staff`, `storage_mb`, `domains`);
  áp dụng cho tạo sản phẩm, mời nhân viên, upload media, tạo custom domain; khoá dòng tenant
  để tuần tự hoá suất cuối; hạ gói không xóa dữ liệu.
- Puck component premium: chặn tại API thật `PUT /api/admin/site-pages/{slug}/draft` và
  publish (422 lỗi `data`), mở khi gói có `premium_components` hoặc `component:<key>`,
  hạ gói không sửa/xóa bản đã xuất bản.

### C2 System Health
- Hai API yêu cầu quyền `system.health.view`, chỉ đọc snapshot đã lưu. Không còn endpoint cho trình duyệt kích hoạt đo hoặc cập nhật cảnh báo.
- `GET /system-health` trả snapshot gần nhất (chưa có: `data: null`). `GET /system-health/snapshots` trả `data: {latest, history, window_minutes:30, collected_every_seconds:60, server_time}`. `history` sắp theo thời gian, tối đa một điểm cuối mỗi phút. Giá trị `null` hoặc khoảng trống không phải số 0. Luôn đối chiếu `collected_at` để nhận diện số liệu cũ.
- Backend chạy `system-health:collect` mỗi phút để đo và đánh giá cảnh báo. API mean/p95 (nearest-rank), tỷ lệ lỗi và số mẫu tính từ tối đa 256 request API đầu tiên có số đo trong phút vừa kết thúc; không tính chính các lượt đọc System Health. Không suy ra p95 từ mean ở snapshot cũ. CPU là load average một phút chia số lõi, giới hạn 100%, không phải CPU busy time. Các số đo hạ tầng thuộc máy backend, không đại diện cả hai VPS.
- Job prune mỗi ngày xóa snapshot do scheduler tạo đã quá 7 ngày; giữ nguyên snapshot thủ công cũ và lịch sử cảnh báo. Khi scheduler dừng, giao diện có thể hiển thị dữ liệu cũ hoặc chưa có mẫu, không được suy ra hệ thống đang khỏe.

### C3 Analytics / Export
- `GET /analytics?from&to` → KPIs theo mục 4 (tenants, users, MRR/ARR/ARPU,
  churn/retention, trial-to-paid, SaaS revenue, support, commerce).
  `partial_sources` báo nguồn chỉ lấy được một phần/không đủ dữ liệu.
- Commerce/GMV đọc từ bảng trung tâm `tenant_daily_metrics` (không fanout schema tenant
  đồng bộ khi gọi dashboard/analytics). Command `php artisan metrics:aggregate-daily
  {--date=YYYY-MM-DD}` (scheduler chạy 00:15 hằng ngày, mặc định hôm qua) tổng hợp theo
  từng shop: `orders_count` (confirmed/completed), `gmv`, `sandbox_paid_orders`,
  `sandbox_paid_amount`, `source_status` ok/error.
- `kpis.commerce` gồm: `available`, `partial`, `source: tenant_daily_metrics`,
  `expected_tenant_days`, `recorded_tenant_days`, `missing_tenant_days`, `tenants_available/unavailable`,
  `orders`, `gmv`, `aov`, `sandbox_paid_orders`, `sandbox_paid_amount`, `non_sandbox_gmv`,
  `reconciliation:{gmv, sandbox_paid_amount, non_sandbox_gmv, note}`.
  `sandbox_paid_amount` là phần GMV đã trả qua Bank Hub/SePay sandbox (mô phỏng), tuyệt đối
  không phải doanh thu thật/Tenantify; thiếu ngày/shop hoặc shop lỗi nguồn → `partial:true`
  và `missing_tenant_days > 0`. Dashboard extended đọc cùng nguồn này.
  Chưa có ngày nào được tổng hợp → `available:false, partial:true` (báo chưa có dữ liệu).
- `GET /tenants/export?format=csv` (cùng filter với `GET /tenants`); CSV chống
  formula injection (tiền tố `'` cho ô bắt đầu bằng `= + - @`). Header
  `X-Export-Partial` / `X-Export-Rows` báo rõ nếu bị cắt do vượt 5000 dòng.

### API-only Super Admin (Filament retired)
- Filament panel, resources, widgets, provider và `FilamentAuditObserver` đã được gỡ bỏ.
  Cổng quản trị nền tảng chỉ dùng API `/api/superadmin/*` (Next.js Super Admin portal);
  route web PDF hóa đơn cũ đã bỏ, PDF tải qua `GET /api/superadmin/invoices/{id}/pdf`.
- `UserPlatformGuardObserver` chặn hạ/khóa super admin đang hoạt động cuối cùng và giữ
  `is_super_admin` khớp `platform_role` trên mọi đường ghi Eloquent/API.
- Không tạo shop trực tiếp qua Eloquent/API ngoài luồng provisioning: `TenantPolicy::create = false`,
  shop tạo qua `POST /tenants` hoặc luồng `POST /api/auth/stores` có owner/domain/subscription.

## Bổ sung theo review (2026-12-17)

- **Session hiện hữu**: token không lưu role/quyền/trạng thái; mỗi request đọc lại
  `users.platform_role`/`is_super_admin`/`locked_at`, `user_tenants.role`,
  `tenants.status`. Đổi quyền/khóa/tạm dừng có hiệu lực ngay với token cũ; gỡ quyền
  nền tảng trả 403 trên mọi API `/api/superadmin`.
- **Thông báo theo lịch & hết hạn tạm dừng**: command `announcements:publish-due`,
  `tenants:lift-expired-suspensions` chạy mỗi phút (withoutOverlapping), idempotent.
- **Merchant subscription mới**: xem thêm key `can_provision_new_store` trong
  `GET /api/subscription`; endpoint `GET /api/admin/subscription` cho phạm vi shop.
- **Billing mới**: xem B1 chi tiết (payment verification, reconciliation table/API,
  payment-instructions, merchant invoices).
- **Ràng buộc UI frontend**: ẩn nút tạo shop mới khi `can_provision_new_store=false`
  (hoặc hiển thị yêu cầu chọn gói mới); hiển thị `notice` từ `storefront-status`/
  `tenant-info` và chặn checkout khi `open_for_sales=false`; hiển thị
  `payment_instructions` chỉ khi `payment_instructions_available=true`; hiện cảnh báo
  khi `needs_reconciliation`.

## Gaps còn mở

- Frontend/E2E chưa triển khai cho các contract mới (worker backend chỉ bàn giao API).
- Announcement channel `email_simulated` chỉ ghi delivery mô phỏng, không gửi email ngoài.
- Thanh toán SaaS thật vẫn chưa mở; mọi giao dịch bị giới hạn `environment=sandbox`.
- `metrics:aggregate-daily` xử lý một ngày mỗi lần chạy; ngày hiện tại sẽ báo `partial`
  (thiếu ngày) cho tới lần tổng hợp kế tiếp. Chưa stress-test đồng thời nhiều worker
  cho quota/job metrics; khoá dòng tenant đã tuần tự hoá suất quota cuối.
- `GET /payment-monitoring` vẫn tổng hợp theo yêu cầu (on-demand) trên schema từng shop,
  chưa chuyển sang bảng metrics định kỳ; có thể chậm khi nhiều shop.
- Hệ thống kiểm tra quyền sử dụng thành phần Puck khi cửa hàng lưu trang.
- Hai test PostgreSQL thật là opt-in, bị skip trong bộ test thường:
  `SuperAdminPostgresIsolationTest` (`TENANTIFY_PG_ISOLATION=1`) không bị sửa trong đợt này;
  `PostgresBackupRestoreDrillIntegrationTest` (`TENANTIFY_PG_RESTORE_DRILL=1`).

## Kiểm chứng đợt cuối (2026-12-17)

- `puck_templates.required_plan_id`: thực thi lúc lưu/publish/restore/áp dụng/seed; test xác nhận
  template Free dùng component premium bị 422, shop Free giữ nguyên trang đã xuất bản, nâng Pro
  mới áp dụng mẫu, restore bị chặn khi gói yêu cầu bị tắt, shop mới không đủ gói fallback bộ
  trang an toàn. Test: `SuperAdminDomainsTemplatesResourcesTest`.
- Resource usage: PostgreSQL đo `database_mb` thật theo schema (bind schema + `format('%I.%I')`,
  đã kiểm chứng schema có dấu ngoặc kép/khoảng trắng trên PG18 thật); SQLite đánh dấu `estimate`.
  Feature flag theo gói/override vẫn kiểm chứng tại API admin; `/resources` và `/tenants/{id}/usage`
  trả `sources.database_mb` + `database_mb_is_estimate`.
- Drill backup/restore PostgreSQL thật (opt-in `TENANTIFY_PG_RESTORE_DRILL=1`):
  `PostgresBackupRestoreDrillIntegrationTest` dựng 2 cluster PG18 disposable (nguồn + đích) trên
  loopback, chạy migrate + dữ liệu mẫu, `pg_dump` thật, `restoreDrill` thật qua `createdb`,
  `pg_restore`, `psql`, `dropdb` vào database mới tạo; xác nhận schema/relations/count/manifest,
  DB đích được xoá sạch, dữ liệu nguồn còn nguyên, và drill từ chối khi trỏ về cluster nguồn.
  Kết quả: **1 test, 30 assertions passed**.
- Test A/B PostgreSQL thật hiện hữu `SuperAdminPostgresIsolationTest` (không sửa file) chạy lại
  opt-in với `TENANTIFY_PG_ISOLATION=1`: **1 test, 126 assertions passed**.
- Bộ test thường (`composer test`): **451 tests, 449 passed, 2 skipped (opt-in PG), 5041 assertions**;
  `composer lint` (Pint) passed.

## Ma trận A0: màn hình → API → quyền → dữ liệu → test

| Màn hình / module | API chính | Quyền | Bảng chính | Test |
|---|---|---|---|---|
| Dashboard / Analytics | `/dashboard`, `/analytics` | `platform.view` | tenants, subscriptions, users, platform_invoices, support_tickets | SuperAdminContractTest, SuperAdminTenantLifecycleTest, SuperAdminAnalyticsHealthBackupTest |
| Tenants / lifecycle | `/tenants*`, `/domains*`, `/transfer-owner*` | `tenants.view`, `tenants.manage` | tenants, domains, tenant_domains, tenant_status_histories, ownership_transfers | SuperAdminContractTest, SuperAdminTenantLifecycleTest, SuperAdminDomainsTemplatesResourcesTest, SuperAdminSupportOwnershipTest |
| Users / Security | `/users*`, `/security/login-attempts` | `users.view`, `users.manage` | users, personal_access_tokens, platform_login_attempts, audit_logs | SuperAdminAccessTest, SuperAdminAccountSecurityTest, SuperAdminRbacAuditTest |
| Roles & Permissions | `/roles`, `/access-context`, `/users/{id}/platform-role` | `platform.view`, `roles.manage` | users.platform_role, audit_logs | SuperAdminRbacAuditTest |
| Plans / Subscriptions | `/plans*`, `/subscriptions*`, `/tenants/{id}/subscription(s)` | `subscriptions.view`, `subscriptions.manage` | plans, subscriptions | SuperAdminContractTest, SuperAdminSubscriptionContractTest, SuperAdminBillingTest |
| Billing / Invoices / Transactions / Coupons | `/invoices*`, `/invoices/{id}/payment-instructions`, `/transactions*`, `/coupons*`, `/billing/reconciliation`, `/billing/sepay-sandbox/events`, `/api/webhooks/sepay-saas`; merchant `/api/subscription/invoices*` | `billing.view`, `billing.manage` | platform_invoices, saas_transactions, saas_gateway_events, saas_payment_reconciliations, coupons, coupon_redemptions | SuperAdminPlatformInvoiceContractTest, SuperAdminBillingTest |
| Payment monitoring | `/payment-monitoring*` | `operations.view` | bank_hub_connections, bank_hub_payments, payment_reconciliations, webhook_deliveries | SuperAdminDomainsTemplatesResourcesTest |
| Support Tickets / Announcements | `/support-tickets*`, `/announcements*`; merchant `/api/admin/support-tickets*`, `/announcements` | `tickets.view/manage`, `announcements.view/manage` | support_tickets, support_ticket_messages, announcements, announcement_deliveries | SuperAdminSupportOwnershipTest |
| Resources / Feature flags | `/resources*`, `/tenants/{id}/limits`, `/tenants/{id}/feature-flags`; merchant `/api/admin/feature-flags` | `operations.view/manage` | tenant_resource_overrides, feature_flags, tenant_feature_flag_overrides | SuperAdminDomainsTemplatesResourcesTest |
| System Health | `/system-health`, `/system-health/snapshots` | `system.health.view` | system_health_snapshots, system_alerts | SuperAdminSystemHealthTest |
| Storefront status / suspended | `/api/storefront-status`, `/api/tenant-info`, `/api/webhooks/sepay-bank-hub` | public tenant host / callback | tenants, domains, orders (tenant) | SuperAdminTenantLifecycleTest, BankHubCheckoutTest |
| Multi-shop subscription | `/api/subscription*`, `/api/auth/stores`, `/api/admin/subscription` | merchant auth | subscriptions, platform_invoices, user_tenants | MultiShopSubscriptionFlowTest, SubscriptionFlowTest |
| Merchant plan invoices | `/api/subscription/invoices*`, webhook/events | merchant owner/admin + verified sandbox payment | platform_invoices, subscriptions, coupons, coupon_redemptions, saas_payment_reconciliations | MerchantInvoicePlanFlowTest, SuperAdminBillingTest |
| Settings / Maintenance | `/settings*`, middleware maintenance | `settings.view`, `settings.manage` | platform_settings, platform_setting_histories | SuperAdminTenantLifecycleTest |
| Metrics schedule / commerce | `/analytics`, `/dashboard?extended=1`; command `metrics:aggregate-daily` | `platform.view` | tenant_daily_metrics | TenantMetricsAggregationTest, SuperAdminAnalyticsHealthBackupTest |

Dữ liệu test dùng fixture riêng cô lập trong từng test; không chạm dữ liệu thật.

### C4 Dịch vụ sao lưu nội bộ
- SQLite drill: restore vào file SQLite tạm cô lập trong thư mục backup, xoá sau khi xong.
- Dịch vụ từ chối diễn tập PostgreSQL trừ khi cấu hình
  `platform.backup.pg_drill` có `enabled=true` + `isolated=true` + host/username/maintenance_database
  của một máy chủ PostgreSQL cô lập; từ chối nếu host/port trùng connection nguồn.
  Drill tạo database mới random `tenantify_drill_<timestamp>_<random>` bằng `createdb`
  (không bao giờ ghi đè/tái sử dụng database có sẵn), chỉ `pg_restore --dbname=<db mới>`,
  kiểm schema/bảng/count/relation bằng `psql` trên DB mới, rồi `dropdb` đúng DB vừa tạo.
  Không kết nối/đọc/ghi DB nguồn (production); report ghi `live_delta: null`,
  `live_untouched: true`, `cleanup.dropped`, `isolated_target` chỉ là tên DB random.
  Đã kiểm chứng thật bằng `PostgresBackupRestoreDrillIntegrationTest` (opt-in
  `TENANTIFY_PG_RESTORE_DRILL=1`) trên 2 cluster PostgreSQL 18 disposable; xem mục Kiểm chứng đợt cuối.
