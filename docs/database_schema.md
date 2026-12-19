# Schema dữ liệu backend (Laravel + PostgreSQL, schema-per-tenant)

Tài liệu tự chứa cho repo `backend/`. Nguồn chân lý là các migration của checkout hiện tại; nội dung đã đối chiếu ngày 2026-11-28 và cập nhật đường dẫn sau R1–R5 ngày 2026-12-19.

- Central (SaaS nền tảng) nằm ở schema `public`, migration tại `database/migrations/`.
- Dữ liệu nghiệp vụ của từng cửa hàng nằm ở schema `tenant{id}`, migration tại `database/migrations/tenant/`.
- Tenant được tạo/xóa qua pipeline `stancl/tenancy`; schema tenant lấy từ file squash `database/migrations/tenant/2026_01_01_000001_create_tenant_schema.php` cùng các migration tenant bổ sung.
- Mục cuối liệt kê các bảng **chỉ có trong thiết kế mở rộng, chưa có migration**. Không coi các bảng đó là đã triển khai.

Phần nào cần đọc code kèm theo: [GUIDE_DOC_CODE.md](GUIDE_DOC_CODE.md) và [READING_FLOWS.md](READING_FLOWS.md). Bản đồ đầy đủ Model → bảng → connection/ngữ cảnh tenant: [MODEL_SCHEMA_MAP.md](MODEL_SCHEMA_MAP.md) (bổ sung ở R6). Trạng thái đã xác minh và hạng mục còn mở: [`../ROADMAP.md`](../ROADMAP.md).

---

## 1. Central schema (`public`)

### 1.1 Người dùng và định danh

| Bảng | Cột chính | Ghi chú |
|---|---|---|
| `users` | `id`, `name`, `email` (unique), `email_verified_at`, `password`, `remember_token`, `timestamps`, `is_super_admin` (bool, default false) | Tài khoản merchant/super admin. `is_super_admin` thêm ở `2026_09_18_000001`. |
| `password_reset_tokens` | `email` (PK), `token`, `created_at` | Broker đặt lại mật khẩu merchant. |
| `sessions` | `id` (PK), `user_id`, `ip_address`, `user_agent`, `payload`, `last_activity` | Session framework. |
| `personal_access_tokens` | cột Sanctum chuẩn (`id`, `tokenable_type/id`, `name`, `token`, `abilities`, `last_used_at`, `expires_at`, `timestamps`) | Token Sanctum cho merchant và customer. |
| `customer_accounts` | `id`, `name`, `email` (unique), `phone` (nullable, index), `password`, `timestamps` | Danh tính khách **central**, tách khỏi bảng `customers` theo tenant (`2026_11_23_000001`). |
| `customer_email_otps` | `id`, `email` (index), `code_hash`, `attempts`, `expires_at`, `used_at`, `timestamps` | OTP email đăng nhập khách (`2026_11_25_000001`). |

### 1.2 Tenancy

| Bảng | Cột chính | Ghi chú |
|---|---|---|
| `tenants` | `id` (string, PK), `status` (default `active`), `features_override` (json, nullable), `theme_color` (varchar 7, default `#000000`), `data` (json, nullable), `timestamps` | `status`/`features_override` thêm `2026_09_18_000001`; `theme_color` thêm `2026_10_12_135753`; index `status` thêm `2026_11_16_000003`. |
| `domains` | `id`, `domain` (varchar 255, unique), `tenant_id` (FK → `tenants.id`, cascade), `timestamps` | Ánh xạ tên miền/cửa hàng. |
| `user_tenants` | `id`, `user_id` (FK → `users`, cascade), `tenant_id` (FK → `tenants`, cascade), `role` (default `staff`), `permissions` (json, nullable), `timestamps` | Membership merchant–cửa hàng. `permissions` (json) thêm `2026_11_27_000002`: `NULL` giữ quyền suy ra từ `role`; mảng rỗng là phạm vi tường minh không có quyền. Unique (`user_id`,`tenant_id`). |

### 1.3 Thư mời nhân viên (central)

Bảng `staff_invitations` (`2026_11_27_000001`):

| Cột | Kiểu / ràng buộc |
|---|---|
| `id` | bigint PK |
| `tenant_id` | FK → `tenants.id`, cascade |
| `email` | string |
| `name` | string |
| `permissions` | json (nhóm quyền chọn khi mời) |
| `token_hash` | varchar 64, unique (lưu hash, không lưu token thô) |
| `invited_by` | FK → `users.id`, nullable, nullOnDelete |
| `accepted_user_id` | FK → `users.id`, nullable, nullOnDelete |
| `expires_at`, `accepted_at`, `revoked_at`, `last_sent_at` | timestamp; hạn dùng 72 giờ xử lý ở service |
| `timestamps` | |

Index: (`tenant_id`,`email`), (`tenant_id`,`accepted_at`,`revoked_at`).

Quyền nhân viên gắn với `user_tenants.permissions` và bảng nhóm trong `config/tenant_permissions.php` (`staff_groups`). Điểm vào sau R5: [`Merchant\StaffController`](../app/Http/Controllers/Api/Merchant/StaffController.php), [`Merchant\StaffInvitationController`](../app/Http/Controllers/Api/Merchant/StaffInvitationController.php) (`routes/admin.php`, quyền `staff.manage`), [`Api\StaffInvitationAcceptanceController`](../app/Http/Controllers/Api/StaffInvitationAcceptanceController.php) (`routes/api.php`); request `StoreStaffInvitationRequest`, `UpdateStaffMemberRequest` (vẫn ở `Http/Requests/Tenant/`), `StaffInvitationAcceptRequest` (`Http/Requests/Api/`).

### 1.4 Gói cước và hóa đơn nền tảng

| Bảng | Cột chính | Ghi chú |
|---|---|---|
| `plans` | `id`, `name`, `slug` (unique), `price` (decimal 14,2), `interval` (default `month`), `limits` (json), `features` (json), `is_active`, `timestamps` | `2026_09_18_000001`. |
| `subscriptions` | `id`, `user_id` (nullable, FK → `users`, cascade), `tenant_id` (nullable, FK → `tenants`, cascade), `plan_id` (FK → `plans`, cascade), `status` (default `active`), `starts_at`, `ends_at`, `trial_ends_at`, `timestamps` | Gói thuộc tài khoản: `user_id` thêm và `tenant_id` chuyển nullable ở `2026_11_23_000005`; `tenant_id` gắn khi tạo cửa hàng đầu tiên. |
| `platform_invoices` | `id`, `tenant_id` (FK → `tenants`, cascade), `plan_id` (nullable, FK), `invoice_number` (unique), `amount` (decimal 10,2), `status`, `payment_method`, `transaction_id`, `paid_at`, `billing_start`, `billing_end`, `notes`, `timestamps`, `deleted_at` | Hóa đơn SaaS (`2026_10_13_062103`); bổ sung các cột billing ở `2026_12_17_*` (xem [MODEL_SCHEMA_MAP.md](MODEL_SCHEMA_MAP.md)). |
| `invoices` | `id`, `order_id` (unsigned bigint, không FK), `invoice_number` (unique), `total_amount` (15,2), `vat_amount` (15,2, default 0), `status` (default `pending`), `timestamps` | Migration central `2026_10_12_174844` tạo bảng trong `public`. Bảng **cần cho tenant** được tạo lại bằng `database/migrations/tenant/2026_11_26_000002_create_invoices_table.php` (xem 2.9). |

### 1.5 Apps và webhook nền tảng

| Bảng | Cột chính | Ghi chú |
|---|---|---|
| `apps` | `id`, `name`, `client_id` (unique), `client_secret`, `scopes`, `redirect_uri`, `is_active` (default true), `timestamps` | `is_active` thêm ở `2026_10_13_040117`. |
| `app_installations` | `id`, `tenant_id` (FK → `tenants`, cascade), `app_id` (FK → `apps`, cascade), `access_token`, `timestamps` | App đã cài theo shop. |

### 1.6 Thanh toán Bank Hub (central)

Bảng `bank_hub_connections` (`2026_11_26_000001`) — mỗi shop một kết nối:

| Cột | Kiểu / ràng buộc |
|---|---|
| `id` | bigint PK |
| `tenant_id` | string, unique, FK → `tenants.id`, cascade |
| `company_xid` | uuid, nullable, unique |
| `account_xid` | uuid, nullable |
| `bank_bin` | varchar 6, nullable |
| `bank_name`, `account_holder` | string, nullable |
| `account_number` | varchar 34, nullable |
| `accounts_checked_at` | timestamp, nullable |
| `timestamps` | |

Điểm vào sau R4–R5: [`Merchant\BankHubConnectionController`](../app/Http/Controllers/Api/Merchant/BankHubConnectionController.php) (`routes/admin.php`, quyền `owner`), service [`Services\Payment\BankHubService`](../app/Services/Payment/BankHubService.php), cấu hình `config/services.php` (`sepay_bank_hub`) và env `SEPAY_BANK_HUB_SIMULATION_ENABLED` cho nút mô phỏng sandbox. Hộp thư IPN trung tâm `payment_notifications` (central, `tenant_id` nullable) và các bảng billing mới hơn được liệt kê trong [MODEL_SCHEMA_MAP.md](MODEL_SCHEMA_MAP.md).

### 1.7 Bảng framework

`cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs` do migration mặc định Laravel tạo. Bảng `notification_logs`/`notification_templates` đã bị drop ở `2026_11_23_000002` (thay bằng SMTP) và không còn dùng.

---

## 2. Tenant schema (`tenant{id}`)

Nguồn: `database/migrations/tenant/2026_01_01_000001_create_tenant_schema.php` (squash toàn bộ schema tenant) + các migration tenant bổ sung bên dưới. Không có `tenant_id` trong bảng tenant-local; không có FK sang central.

### 2.1 Catalog và media

| Bảng | Cột chính |
|---|---|
| `media` | `id`, `disk` (default `public`), `path`, `url`, `mime_type`, `size_bytes` (default 0), `alt_text` (nullable), `timestamps` |
| `categories` | `id`, `name`, `slug` (unique), `parent_id` (nullable, FK self, nullOnDelete), `media_id` (nullable, FK → `media`, nullOnDelete), `timestamps` |
| `products` | `id`, `category_id` (nullable, FK, nullOnDelete), `name`, `slug`, `description` (nullable), `brand` (nullable), `base_price` (14,2, default 0), `specs` (json, nullable), `is_active` (default true), `timestamps`; index `category_id`, index `is_active` |
| `attributes` | `id`, `name`, `code` (unique), `type` (default `select`), `timestamps` |
| `attribute_values` | `id`, `attribute_id` (FK cascade), `value`, `label` (nullable), `color_code` (nullable), `timestamps` |
| `product_variants` | `id`, `product_id` (FK cascade), `sku` (unique), `price` (14,2), `compare_at_price` (nullable), `stock_quantity` (default 0), `barcode` (nullable), `options_summary` (json, nullable), `is_active` (default true), `timestamps`; index `sku` |
| `variant_attribute_values` | `id`, `variant_id` (FK cascade), `attribute_id` (FK cascade), `attribute_value_id` (FK cascade), `timestamps`; unique (`variant_id`,`attribute_id`) |
| `product_images` | `id`, `product_id` (FK cascade), `variant_id` (nullable, FK nullOnDelete), `media_id` (FK cascade), `is_thumbnail` (default false), `sort_order` (default 0), `timestamps` |

Lưu ý so với thiết kế cũ: `products.slug` **không** unique ở migration; `products` dùng cột `specs` (json) thay vì `tags`; `product_variants` có `stock_quantity` là nguồn tồn chính, không có `cost_price`/`weight_grams`.

### 2.2 Khách, giỏ và đơn

| Bảng | Cột chính |
|---|---|
| `customers` | `id`, `name`, `email` (nullable, index), `phone` (32, index, **nullable** từ `2026_11_23_000006`), `password` (nullable), `gender` (nullable), `default_address` (json, nullable), `loyalty_points` (default 0), `customer_account_id` (nullable, unique, thêm `2026_11_23_000005`, trỏ `customer_accounts` central, không FK), `timestamps` |
| `carts` | `id`, `customer_id` (nullable, FK nullOnDelete), `session_id` (128, nullable, index), `timestamps` |
| `cart_items` | `id`, `cart_id` (FK cascade), `variant_id` (FK cascade), `quantity` (default 1), `timestamps`; unique (`cart_id`,`variant_id`) |
| `orders` | `id`, `order_number` (32, unique), `customer_id` (nullable, FK nullOnDelete), `customer_name`, `customer_phone` (32), `customer_email` (nullable), `status` (default `open`), `financial_status` (default `pending`), `fulfillment_status` (default `unfulfilled`), `payment_method` (default `cod`), `subtotal`, `discount_total`, `shipping_total`, `grand_total`, `shipping_address` (json), `notes` (nullable), `timestamps` |
| `order_items` | `id`, `order_id` (FK cascade), `variant_id` (nullable, FK nullOnDelete), `product_name`, `variant_title` (nullable), `sku` (64), `price`, `quantity`, `total`, `options_snapshot` (json, nullable), `timestamps` |

`orders`/`order_items` lưu snapshot để không phụ thuộc catalog sau này. Checkout ghi đơn, giữ chỗ tồn và dọn giỏ trong một transaction: [`Storefront\CheckoutController`](../app/Http/Controllers/Api/Storefront/CheckoutController.php) → [`Services\Checkout\OrderPlacementService`](../app/Services/Checkout/OrderPlacementService.php) + [`Services\Inventory\InventoryService`](../app/Services/Inventory/InventoryService.php); các bảng checkout bổ sung (`checkout_quotes`, `checkout_quote_lines`, `checkout_submissions`, `discount_redemptions`, ...) xem [MODEL_SCHEMA_MAP.md](MODEL_SCHEMA_MAP.md).

### 2.3 Kho và địa điểm

| Bảng | Cột chính |
|---|---|
| `locations` | `id`, `name`, `code` (50, unique), `address` (nullable), `province_id` (nullable), `district_id` (nullable), `is_fulfillment` (default true), `is_default` (default false), `is_active` (default true), `timestamps` |
| `inventory_levels` | `id`, `location_id` (FK cascade), `variant_id` (FK cascade), `on_hand`, `committed`, `available`, `incoming` (default 0), `timestamps`; unique (`location_id`,`variant_id`) |
| `inventory_reservations` | `id`, `checkout_id` (64, index), `location_id` (FK), `variant_id` (FK), `quantity`, `status` (default `reserved`), `expires_at` (index), `timestamps` |
| `inventory_movements` | `id`, `location_id` (FK), `variant_id` (FK), `quantity_delta`, `balance_after`, `action_type` (40), `reference_type` (nullable), `reference_id` (nullable), `created_by` (nullable), `timestamps`; index (`variant_id`,`location_id`), (`reference_type`,`reference_id`) |
| `stock_transfers` | `id`, `transfer_number` (50, unique), `from_location_id` (FK restrict), `to_location_id` (FK restrict), `status` (default `draft`), `notes` (nullable), `shipped_at`, `received_at`, `created_by`, `timestamps` |
| `stock_transfer_items` | `id`, `stock_transfer_id` (FK cascade), `variant_id` (FK cascade), `quantity_sent`, `quantity_received` (default 0), `timestamps`; unique (`stock_transfer_id`,`variant_id`) |

Điểm vào sau R4–R5: [`Merchant\InventoryController`](../app/Http/Controllers/Api/Merchant/InventoryController.php), [`Merchant\LocationController`](../app/Http/Controllers/Api/Merchant/LocationController.php), [`Merchant\FulfillmentController`](../app/Http/Controllers/Api/Merchant/FulfillmentController.php), [`Merchant\OrderController`](../app/Http/Controllers/Api/Merchant/OrderController.php), [`Merchant\ReturnController`](../app/Http/Controllers/Api/Merchant/ReturnController.php); service [`Services\Inventory\InventoryService`](../app/Services/Inventory/InventoryService.php), [`Services\Returns\ReturnService`](../app/Services/Returns/ReturnService.php), [`Services\Orders\OrderLifecycleService`](../app/Services/Orders/OrderLifecycleService.php).

### 2.4 Giao hàng và đổi trả

| Bảng | Cột chính |
|---|---|
| `fulfillments` | `id`, `order_id` (FK cascade), `status` (default `pending`), `tracking_number` (nullable), `shipping_provider` (nullable), `timestamps` |
| `order_returns` | `id`, `order_id` (FK cascade), `reason` (nullable), `status` (`enum pending/received/restocked`, default `pending`), `image_media_ids` (json, nullable), `timestamps` |

### 2.5 Khuyến mãi và phân khúc khách

| Bảng | Cột chính |
|---|---|
| `discounts` | `id`, `code` (unique), `type` (`enum percentage/fixed`), `value` (10,2), `min_requirement` (10,2, nullable), `usage_limit` (nullable), `start_date` (nullable), `end_date` (nullable), `timestamps`, `deleted_at` |
| `customer_segments` | `id`, `name`, `description` (nullable), `criteria` (json, nullable), `timestamps` |

### 2.6 Đánh giá

| Bảng | Cột chính |
|---|---|
| `reviews` | `id`, `tenant_id`, `product_id` (FK cascade), `customer_id` (FK cascade), `rating` (tinyint unsigned), `comment` (nullable), `status` (default `pending`), `timestamps`; index (`tenant_id`,`product_id`,`status`) |
| `review_images` | `id`, `review_id` (FK cascade), `media_id` (FK cascade), `sort_order` (default 0), `timestamps` |

### 2.7 Puck (site pages)

Bảng `site_pages` (editor Puck, tách draft/published):

| Cột | Kiểu / ràng buộc |
|---|---|
| `id` | bigint PK |
| `slug` | varchar 120, unique |
| `title` | varchar 180 |
| `published_title` | varchar 180, nullable (tránh lộ title nháp) |
| `page_type` | varchar 24 (`home` / `content` / `policy` / `product` / `collection` theo `SitePageService::PAGE_TYPES`) |
| `draft_data` | jsonb |
| `published_data` | jsonb, nullable |
| `draft_version` | unsigned int, default 1 |
| `published_version` | unsigned int, nullable |
| `published_at` | timestampTz, nullable |
| `timestamps` | timestampTz |

Bảng `site_page_versions` (`2026_12_17_000001`): `id`, `site_page_id` (FK → `site_pages`, cascade), `version`, `title` (nullable), `data` (jsonb), `published_at` (nullable), `timestamps`; unique (`site_page_id`,`version`). Migration backfill snapshot từ trang đã publish trước đó.

Điểm vào sau R2/R5: model `App\Models\SitePage`, `App\Models\SitePageVersion`; service [`Services\SitePage\SitePageService`](../app/Services/SitePage/SitePageService.php) (allowlist block, giới hạn số block/kích thước/độ sâu, hydrate media theo `mediaId`, publish tách khỏi draft), [`Services\SitePage\SitePageValidator`](../app/Services/SitePage/SitePageValidator.php), [`SitePageTheme`](../app/Services/SitePage/SitePageTheme.php), [`SitePageDiff`](../app/Services/SitePage/SitePageDiff.php), [`SitePageMedia`](../app/Services/SitePage/SitePageMedia.php); request `SaveSitePageDraftRequest`/`PublishSitePageRequest`/`CreateSitePageRequest`/`RestoreSitePageVersionRequest` (vẫn ở `Http/Requests/Tenant/`); controller [`Merchant\SitePageAdminController`](../app/Http/Controllers/Api/Merchant/SitePageAdminController.php) (admin) và [`Storefront\SitePageController`](../app/Http/Controllers/Api/Storefront/SitePageController.php) (public). Route trong `routes/admin.php` (`/api/admin/site-pages/*`, quyền `site_pages.manage`) và `routes/tenant.php` (`/api/site-pages/{slug}`, `/api/product-layout/{identifier}`, `/api/storefront-theme`). Seeder `TenantSitePageSeeder` tạo 6 trang mặc định (`home`, `about`, `contact`, `shipping-policy`, `return-policy`, `privacy-policy`). Quyền `site_pages.manage` nằm trong allowlist `staff` và nhóm `staff_groups.design` của `config/tenant_permissions.php`. Cache public theo `tenant_<id>_site_page_<slug>_v<version>_payload2`, không cache draft.

### 2.8 Bank Hub theo tenant

Bảng `bank_hub_payments` (`2026_11_26_000001`) — snapshot nhận tiền cùng đơn:

| Cột | Kiểu / ràng buộc |
|---|---|
| `order_id` | FK → `orders`, cascade, PK |
| `transfer_code` | varchar 40, unique |
| `token_hash` | char 64, unique (token tra trạng thái) |
| `account_xid` | uuid |
| `bank_bin` | varchar 6 |
| `bank_name`, `account_holder` | string |
| `account_number` | varchar 34 |
| `amount_vnd` | unsigned bigint |
| `transaction_id` | varchar 100, nullable, unique |
| `paid_at` | timestamp, nullable |
| `timestamps` | |

Điểm vào sau R3–R5: [`Storefront\BankHubCheckoutController`](../app/Http/Controllers/Api/Storefront/BankHubCheckoutController.php) (availability/status/simulate, `routes/tenant.php`), [`Api\BankHubIpnController`](../app/Http/Controllers/Api/BankHubIpnController.php) (`POST /api/webhooks/sepay-bank-hub`, `routes/api.php`), service [`Services\Payment\BankHubService`](../app/Services/Payment/BankHubService.php) và [`Services\Payment\BankHubIpnSettlementService`](../app/Services/Payment/BankHubIpnSettlementService.php). IPN chỉ chuyển `paid` khi khớp tài khoản, mã chuyển khoản và số tiền; gửi lặp chỉ ghi một giao dịch nhờ `payment_notifications.createOrFirst`. Callback VNPay legacy giữ ở `GET/POST /api/checkout/vnpay-callback` với [`Api\VNPayCallbackController`](../app/Http/Controllers/Api/VNPayCallbackController.php), [`Services\Payment\VNPayService`](../app/Services/Payment/VNPayService.php) và [`Services\Payment\VNPaySettlementService`](../app/Services/Payment/VNPaySettlementService.php). Các bảng `payment_events`, `payment_reconciliations`, `payment_reconciliation_audits`, `payment_notices`, `order_refunds`, `cod_settlements`, `cod_settlement_items` (tenant) xem [MODEL_SCHEMA_MAP.md](MODEL_SCHEMA_MAP.md).

### 2.9 Hóa đơn theo tenant

Bảng `invoices` (`2026_11_26_000002`) khớp cấu trúc bản central:

`id`, `order_id` (unsigned bigint, **không FK**), `invoice_number` (unique), `total_amount` (15,2), `vat_amount` (15,2, default 0), `status` (default `pending`), `timestamps`.

Model `App\Models\Invoice` là model tenant nên bảng phải tồn tại trong schema tenant; migration central trước đây chỉ tạo ở `public`. Kiểm bằng `InvoiceSchemaPlacementTest`.

### 2.10 Webhook tenant

| Bảng | Cột chính |
|---|---|
| `webhooks` | `id`, `topic`, `target_url`, `timestamps` |
| `webhook_deliveries` | `id`, `idempotency_key` (uuid, unique), `webhook_id` (FK cascade), `status`, `response_code` (nullable), `payload` (json, nullable), `response_body` (nullable), `timestamps` |

### 2.11 Bảng bổ sung sau bản đối chiếu 2026-11-28

Các bảng tenant/central thêm từ migration sau ngày đối chiếu gốc (ví dụ tenant `product_spec_templates`, `product_embeddings`, `checkout_quotes`, `checkout_quote_lines`, `checkout_submissions`, `discount_redemptions`, `inventory`/`order` bổ sung, `payment_events`, `payment_reconciliations`, `payment_reconciliation_audits`, `payment_notices`, `order_refunds`, `cod_settlements`, `cod_settlement_items`, `order_notification_reads`, `order_notification_settings`, `invoice_number_sequences`; central `payment_notifications`, `saas_transactions`, `saas_gateway_events`, `saas_payment_reconciliations`, `coupons`, `coupon_redemptions`, `platform_settings`, `announcements`, `support_tickets`, `feature_flags`, `backup_runs`, `audit_logs`, ...) được liệt kê đầy đủ cùng migration và connection tại [MODEL_SCHEMA_MAP.md](MODEL_SCHEMA_MAP.md).

---

## 3. Chỉ có trong thiết kế mở rộng (chưa có migration)

Các bảng sau xuất hiện trong thiết kế Shopify-like ban đầu nhưng **không** được tạo bởi migration hiện tại. Giữ ở đây để tham chiếu hướng mở rộng, không dùng để khẳng định đã triển khai:

- Catalog nâng cao: `collections`, `collection_rules`, `collection_products`, `metafield_definitions`, `metafields`, `seo_metadata`.
- CMS tĩnh: `pages`, `banners`, `settings` (Puck dùng `site_pages` thay thế).
- Khách nâng cao: `customer_addresses`, `segment_rules`, `loyalty_transactions`.
- Checkout nhiều bước: `checkouts`, `checkout_items` (checkout hiện ghi thẳng `orders`/`order_items`).
- Bán hàng nâng cao: `sales_channels`, `order_transactions`, `fulfillment_items`, `shipment_tracking_events`, `refunds`, `order_return_items`.
- Khuyến mãi nâng cao: `discount_codes`, `discount_targets`.
- Hóa đơn chi tiết: `invoice_items`, `analytics_events`, `audit_logs`.
