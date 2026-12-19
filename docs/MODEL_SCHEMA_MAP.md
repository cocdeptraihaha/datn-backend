# Bản đồ Model → bảng → connection/tenant

**Trạng thái:** R6 — bản đồ hoàn chỉnh tại mốc backend `b3ef2e7` ngày 19/12/2026; không đổi namespace Model.

**Phạm vi:** 85 class Model trong `app/Models/` (không tính trait) và model `Domain` của Stancl cấu hình ở [`config/tenancy.php`](../config/tenancy.php). Không đổi namespace Model.

## 1. Connection, bootstrap và ngữ cảnh

- [`config/database.php`](../config/database.php): connection mặc định `env('DB_CONNECTION', 'sqlite')`; có thêm connection tên `central` và `tenant` (PostgreSQL). [`config/tenancy.php`](../config/tenancy.php) đặt `central_connection = env('DB_CONNECTION', 'central')`; template tenant lấy `TENANCY_TEMPLATE_CONNECTION` nếu có, nếu không thì dùng `central_connection`; `prefix = tenant`, `suffix = ''`.
- Bootstrappers: `DatabaseTenancyBootstrapper` (lớp con riêng tại [`DatabaseTenancyBootstrapper.php`](../app/Tenancy/DatabaseTenancyBootstrapper.php)), `FilesystemTenancyBootstrapper`, `QueueTenancyBootstrapper`.
- Khi `tenancy()->initialize($tenant)`: `DatabaseManager::connectToTenant` purge connection `tenant`, tạo lại từ template với `search_path` = tên schema/schema file (`tenant` + id, trừ khi override trong test), rồi đặt `database.default = 'tenant'`. Khi `tenancy()->end()`: purge `tenant`, trả mặc định về `central_connection` ([`DatabaseManager.php`](../vendor/stancl/tenancy/src/Database/DatabaseManager.php), [`PostgreSQLSchemaManager.php`](../vendor/stancl/tenancy/src/TenantDatabaseManagers/PostgreSQLSchemaManager.php)). `config/database.php` ghi chú persistent PDO dùng lại `search_path`, nên việc purge/reset của bootstrapper là ranh giới cần giữ.
- `DatabaseTenancyBootstrapper` chỉ kiểm tra schema tồn tại khi `APP_ENV=local`, theo `tenancy.database.schema_check` (`cached` mặc định, `always`, `never`), cache `tenancy_schema_ok:{id}` 30 phút; môi trường khác bỏ qua bước kiểm tra này.
- Model tenant (không override connection) đi theo connection mặc định: là `tenant` khi đang trong ngữ cảnh tenant, là connection central khi không khởi tạo tenancy. Model central pin [`UsesCentralConnection.php`](../app/Models/Concerns/UsesCentralConnection.php) hoặc `getConnectionName()` nên luôn trỏ `central_connection`, kể cả lúc tenancy đang bật.
- Kế thừa: `Tenant` kế thừa `Stancl\Tenancy\Database\Models\Tenant` (đã pin central) và implements `TenantWithDatabase`, dùng `HasDatabase`, `HasDomains`; `User`, `Customer`, `CustomerAccount` kế thừa `Authenticatable`; `PersonalAccessToken` kế thừa model Sanctum và được đăng ký ở `AppServiceProvider`; còn lại kế thừa `Illuminate\Database\Eloquent\Model`. Không có base Model riêng, không có `$table` override trong `app/Models` (tên bảng theo quy ước số nhiều).
- Tổng hợp 85 Model: **44 tenant schema**, **39 central được pin** (27 dùng trait + 11 override `getConnectionName()` + `Tenant` từ BaseTenant), **2 phụ thuộc ngữ cảnh** (`App`, `AppInstallation`). Ngoài `app/Models` còn model central `Domain` của Stancl.

| Luồng | Cơ chế vào ngữ cảnh | Connection khi xử lý |
|---|---|---|
| Storefront (`routes/tenant.php`) | `UseRequestedTenantHost`, `InitializeTenancyByDomain`, `PreventAccessFromCentralDomains` | `tenant` cho model tenant; model central vẫn central |
| Merchant Admin (`routes/api.php`) | `InitializeTenancyForAdmin`: kiểm tra membership (`X-Tenant-Id` hoặc membership đầu tiên), hoặc support session; initialize tenant và luôn `end()` trong `finally`. Được ưu tiên trước `SubstituteBindings` ở [`bootstrap/app.php`](../bootstrap/app.php) | `tenant` |
| Platform/Super Admin | Host platform + Sanctum + `superadmin`, không initialize tenant | central |
| Callback trung tâm | `POST /api/webhooks/sepay-bank-hub` không có middleware tenant; đọc `BankHubConnection`/`Tenant` central rồi gọi `$tenant->run(...)` cho dữ liệu shop ([`BankHubIpnController.php`](../app/Http/Controllers/Api/BankHubIpnController.php)). SaaS webhook và `/api/apps/install` cũng ở ngữ cảnh central | central rồi chuyển `tenant` theo callback |
| Queue worker | [`QueueTenancyBootstrapper.php`](../vendor/stancl/tenancy/src/Bootstrappers/QueueTenancyBootstrapper.php): khi dispatch lúc tenancy bật, gắn `tenant_id` vào payload job (trừ connection có `central => true`); khi `JobProcessing`/`JobRetryRequested` initialize tenant theo payload; khi `JobProcessed`/`JobFailed` trả về trạng thái trước đó, payload không có `tenant_id` thì `end()` | Theo từng job, rồi trả central sau khi job xong |
| Command nền | `ExpireBankHubPayments` lặp `Tenant::query()->assigned()` và `$tenant->run(...)`; các command khác tự `initialize`/`end` trong `try/finally` (ví dụ [`RebuildProductEmbeddings.php`](../app/Console/Commands/RebuildProductEmbeddings.php), [`CheckBankHubDelivery.php`](../app/Console/Commands/CheckBankHubDelivery.php), [`SeedDemoCatalog.php`](../app/Console/Commands/SeedDemoCatalog.php)) | Theo từng shop, trả lại ngữ cảnh trước |

## 2. Bản đồ đầy đủ 85 Model

Ký hiệu connection: `tenant` = không override, theo connection mặc định (cần ngữ cảnh tenant); `central` = pin `central_connection`; `central (tenant_id)` = bảng central có cột `tenant_id` để lọc logic theo shop; `central (toàn cục)` = bảng central dùng chung toàn nền tảng.

### 2.1 Tenant schema — connection mặc định `tenant` (44)

Các bảng được tạo trong [`2026_01_01_000001_create_tenant_schema.php`](../database/migrations/tenant/2026_01_01_000001_create_tenant_schema.php) và các migration tiếp theo trong `database/migrations/tenant/`.

| Model | Bảng | Connection | Ghi chú |
|---|---|---|---|
| [Media](../app/Models/Media.php) | `media` | tenant | Dùng `tenant_id` gián tiếp qua quan hệ sản phẩm/đánh giá |
| [Category](../app/Models/Category.php) | `categories` | tenant | |
| [Product](../app/Models/Product.php) | `products` | tenant | |
| [ProductVariant](../app/Models/ProductVariant.php) | `product_variants` | tenant | |
| [ProductImage](../app/Models/ProductImage.php) | `product_images` | tenant | |
| [Attribute](../app/Models/Attribute.php) | `attributes` | tenant | |
| [AttributeValue](../app/Models/AttributeValue.php) | `attribute_values` | tenant | |
| [VariantAttributeValue](../app/Models/VariantAttributeValue.php) | `variant_attribute_values` | tenant | |
| [ProductSpecTemplate](../app/Models/ProductSpecTemplate.php) | `product_spec_templates` | tenant | Tạo ở [`2026_11_29_000001_create_product_spec_templates_table.php`](../database/migrations/tenant/2026_11_29_000001_create_product_spec_templates_table.php) |
| [Location](../app/Models/Location.php) | `locations` | tenant | |
| [InventoryLevel](../app/Models/InventoryLevel.php) | `inventory_levels` | tenant | |
| [InventoryReservation](../app/Models/InventoryReservation.php) | `inventory_reservations` | tenant | |
| [InventoryMovement](../app/Models/InventoryMovement.php) | `inventory_movements` | tenant | |
| [StockTransfer](../app/Models/StockTransfer.php) | `stock_transfers` | tenant | |
| [StockTransferItem](../app/Models/StockTransferItem.php) | `stock_transfer_items` | tenant | |
| [Order](../app/Models/Order.php) | `orders` | tenant | |
| [OrderItem](../app/Models/OrderItem.php) | `order_items` | tenant | |
| [Fulfillment](../app/Models/Fulfillment.php) | `fulfillments` | tenant | |
| [OrderReturn](../app/Models/OrderReturn.php) | `order_returns` | tenant | |
| [OrderRefund](../app/Models/OrderRefund.php) | `order_refunds` | tenant | Tạo ở [`2026_12_19_040001_create_order_refunds_table.php`](../database/migrations/tenant/2026_12_19_040001_create_order_refunds_table.php) |
| [Cart](../app/Models/Cart.php) | `carts` | tenant | |
| [CartItem](../app/Models/CartItem.php) | `cart_items` | tenant | |
| [CheckoutQuote](../app/Models/CheckoutQuote.php) | `checkout_quotes` | tenant | Tạo ở [`2026_12_05_000001_create_checkout_quotes_table.php`](../database/migrations/tenant/2026_12_05_000001_create_checkout_quotes_table.php) |
| [CheckoutQuoteLine](../app/Models/CheckoutQuoteLine.php) | `checkout_quote_lines` | tenant | |
| [CheckoutSubmission](../app/Models/CheckoutSubmission.php) | `checkout_submissions` | tenant | Tạo ở [`2026_12_05_000003_create_checkout_submissions_table.php`](../database/migrations/tenant/2026_12_05_000003_create_checkout_submissions_table.php) |
| [Discount](../app/Models/Discount.php) | `discounts` | tenant | `SoftDeletes` |
| [DiscountRedemption](../app/Models/DiscountRedemption.php) | `discount_redemptions` | tenant | Tạo ở [`2026_12_05_000002_create_discount_redemptions_table.php`](../database/migrations/tenant/2026_12_05_000002_create_discount_redemptions_table.php) |
| [Customer](../app/Models/Customer.php) | `customers` | tenant | `Authenticatable`; nối tài khoản central bằng `customer_account_id` |
| [CustomerSegment](../app/Models/CustomerSegment.php) | `customer_segments` | tenant | |
| [Review](../app/Models/Review.php) | `reviews` | tenant + `BelongsToTenant` | Bảng tenant có cột `tenant_id`; trait của Stancl thêm global scope và tự điền `tenant_id` khi tạo |
| [ReviewImage](../app/Models/ReviewImage.php) | `review_images` | tenant | |
| [BankHubPayment](../app/Models/BankHubPayment.php) | `bank_hub_payments` | tenant | Thanh toán QR của shop; cấu hình tài khoản nằm central ở `BankHubConnection` |
| [PaymentEvent](../app/Models/PaymentEvent.php) | `payment_events` | tenant | Tạo ở [`2026_12_05_000005_create_payment_evidence_tables.php`](../database/migrations/tenant/2026_12_05_000005_create_payment_evidence_tables.php) |
| [PaymentReconciliation](../app/Models/PaymentReconciliation.php) | `payment_reconciliations` | tenant | Tạo ở cùng migration bằng chứng thanh toán |
| [PaymentReconciliationAudit](../app/Models/PaymentReconciliationAudit.php) | `payment_reconciliation_audits` | tenant | Tạo ở [`2026_12_19_010003_create_payment_reconciliation_audits_table.php`](../database/migrations/tenant/2026_12_19_010003_create_payment_reconciliation_audits_table.php) |
| [Invoice](../app/Models/Invoice.php) | `invoices` | tenant | Migration tenant tạo ở [`2026_11_26_000002_create_invoices_table.php`](../database/migrations/tenant/2026_11_26_000002_create_invoices_table.php); không pin central (`InvoiceSchemaPlacementTest`) |
| [PaymentNotice](../app/Models/PaymentNotice.php) | `payment_notices` | tenant | Tạo ở [`2026_12_19_050001_create_payment_notices_table.php`](../database/migrations/tenant/2026_12_19_050001_create_payment_notices_table.php); khác `PaymentNotification` central |
| [CodSettlement](../app/Models/CodSettlement.php) | `cod_settlements` | tenant | Tạo ở [`2026_12_19_040002_create_cod_settlements_tables.php`](../database/migrations/tenant/2026_12_19_040002_create_cod_settlements_tables.php) |
| [CodSettlementItem](../app/Models/CodSettlementItem.php) | `cod_settlement_items` | tenant | Cùng migration COD settlement |
| [SitePage](../app/Models/SitePage.php) | `site_pages` | tenant | |
| [SitePageVersion](../app/Models/SitePageVersion.php) | `site_page_versions` | tenant | Tạo ở [`2026_12_17_000001_create_site_page_versions_table.php`](../database/migrations/tenant/2026_12_17_000001_create_site_page_versions_table.php) |
| [ProductEmbedding](../app/Models/ProductEmbedding.php) | `product_embeddings` | tenant | Tạo ở [`2026_12_18_000001_create_product_embeddings_table.php`](../database/migrations/tenant/2026_12_18_000001_create_product_embeddings_table.php); vector dùng `public.vector` trên PostgreSQL |
| [Webhook](../app/Models/Webhook.php) | `webhooks` | tenant | Webhook của shop |
| [WebhookDelivery](../app/Models/WebhookDelivery.php) | `webhook_deliveries` | tenant | |

### 2.2 Central được pin — trait `UsesCentralConnection` hoặc `getConnectionName()` (39)

`central (toàn cục)` là bảng dùng chung nền tảng; `central (tenant_id)` là bảng chung nhưng có cột `tenant_id` để cô lập logic theo shop.

| Model | Bảng | Connection / cơ chế | Ghi chú |
|---|---|---|---|
| [Tenant](../app/Models/Tenant.php) | `tenants` | central (`BaseTenant`) | `Stancl\Tenancy\Database\Models\Tenant` dùng `CentralConnection`; custom column khai báo trong model; tạo ở [`2019_09_15_000010_create_tenants_table.php`](../database/migrations/2019_09_15_000010_create_tenants_table.php) |
| [TenantDomain](../app/Models/TenantDomain.php) | `tenant_domains` | central (tenant_id), trait | Domain quản trị nâng cao của shop |
| [TenantStatusHistory](../app/Models/TenantStatusHistory.php) | `tenant_status_histories` | central (tenant_id), trait | Tạo ở [`2026_12_17_000002_create_tenant_lifecycle_tables.php`](../database/migrations/2026_12_17_000002_create_tenant_lifecycle_tables.php) |
| [TenantResourceOverride](../app/Models/TenantResourceOverride.php) | `tenant_resource_overrides` | central (tenant_id unique), trait | Tạo ở [`2026_12_17_000006_create_resources_flags_health_backups_support_access.php`](../database/migrations/2026_12_17_000006_create_resources_flags_health_backups_support_access.php) |
| [TenantFeatureFlagOverride](../app/Models/TenantFeatureFlagOverride.php) | `tenant_feature_flag_overrides` | central (tenant_id), trait | Cùng migration resources/flags |
| [TenantDailyMetric](../app/Models/TenantDailyMetric.php) | `tenant_daily_metrics` | central (tenant_id), trait | Tạo ở [`2026_12_17_000008_add_merchant_invoice_plan_and_daily_metrics.php`](../database/migrations/2026_12_17_000008_add_merchant_invoice_plan_and_daily_metrics.php) |
| [OwnershipTransfer](../app/Models/OwnershipTransfer.php) | `ownership_transfers` | central (tenant_id), trait | Tạo ở migration tenant lifecycle |
| [User](../app/Models/User.php) | `users` | central, `getConnectionName()` | `Authenticatable` + Sanctum; tài khoản merchant/platform |
| [UserTenant](../app/Models/UserTenant.php) | `user_tenants` | central (tenant_id), `getConnectionName()` | Membership + role + permissions; tạo ở [`2026_08_28_130000_create_user_tenants_table.php`](../database/migrations/2026_08_28_130000_create_user_tenants_table.php), thêm quyền ở [`2026_11_27_000002_add_permissions_to_user_tenants_table.php`](../database/migrations/2026_11_27_000002_add_permissions_to_user_tenants_table.php) |
| [PersonalAccessToken](../app/Models/PersonalAccessToken.php) | `personal_access_tokens` | central, `getConnectionName()` | Model token Sanctum thay thế; tạo ở [`2026_08_28_125140_create_personal_access_tokens_table.php`](../database/migrations/2026_08_28_125140_create_personal_access_tokens_table.php) |
| [StaffInvitation](../app/Models/StaffInvitation.php) | `staff_invitations` | central (tenant_id), `getConnectionName()` | Tạo ở [`2026_11_27_000001_create_staff_invitations_table.php`](../database/migrations/2026_11_27_000001_create_staff_invitations_table.php) |
| [AuditLog](../app/Models/AuditLog.php) | `audit_logs` | central (toàn cục), trait | Tạo ở [`2026_12_17_000001_create_platform_rbac_and_audit_tables.php`](../database/migrations/2026_12_17_000001_create_platform_rbac_and_audit_tables.php) |
| [PlatformLoginAttempt](../app/Models/PlatformLoginAttempt.php) | `platform_login_attempts` | central (toàn cục), trait | Cùng migration RBAC/audit |
| [SupportAccessSession](../app/Models/SupportAccessSession.php) | `support_access_sessions` | central (tenant_id), trait | Phiên hỗ trợ của platform vào shop |
| [CustomerAccount](../app/Models/CustomerAccount.php) | `customer_accounts` | central, `getConnectionName()` | `Authenticatable` + Sanctum; tài khoản customer xuyên shop; tạo ở [`2026_11_23_000001_create_customer_accounts_table.php`](../database/migrations/2026_11_23_000001_create_customer_accounts_table.php) |
| [CustomerEmailOtp](../app/Models/CustomerEmailOtp.php) | `customer_email_otps` | central, `getConnectionName()` | Tạo ở [`2026_11_25_000001_create_customer_email_otps_table.php`](../database/migrations/2026_11_25_000001_create_customer_email_otps_table.php) |
| [Plan](../app/Models/Plan.php) | `plans` | central, `getConnectionName()` | `SoftDeletes`; tạo ở [`2026_09_18_000001_create_plans_and_subscriptions_tables.php`](../database/migrations/2026_09_18_000001_create_plans_and_subscriptions_tables.php) |
| [Subscription](../app/Models/Subscription.php) | `subscriptions` | central (tenant_id nullable), `getConnectionName()` | Cùng migration plans/subscriptions; tenant_id có thể null cho gói chưa gắn shop |
| [PlatformInvoice](../app/Models/PlatformInvoice.php) | `platform_invoices` | central (tenant_id), `getConnectionName()` | `SoftDeletes`; hóa đơn SaaS; tạo ở [`2026_10_13_062103_create_platform_invoices_table.php`](../database/migrations/2026_10_13_062103_create_platform_invoices_table.php) |
| [SaasTransaction](../app/Models/SaasTransaction.php) | `saas_transactions` | central (tenant_id nullable), trait | Tạo ở [`2026_12_17_000003_extend_plans_subscriptions_billing.php`](../database/migrations/2026_12_17_000003_extend_plans_subscriptions_billing.php) |
| [SaasGatewayEvent](../app/Models/SaasGatewayEvent.php) | `saas_gateway_events` | central (toàn cục), trait | Cùng migration mở rộng billing |
| [SaasPaymentReconciliation](../app/Models/SaasPaymentReconciliation.php) | `saas_payment_reconciliations` | central (tenant_id nullable), trait | Tạo ở [`2026_12_17_000007_add_billing_verification_and_scheduled_fields.php`](../database/migrations/2026_12_17_000007_add_billing_verification_and_scheduled_fields.php); không nhầm với `PaymentReconciliation` tenant |
| [Coupon](../app/Models/Coupon.php) | `coupons` | central (toàn cục), trait | Coupon nền tảng; tạo ở migration mở rộng billing |
| [CouponRedemption](../app/Models/CouponRedemption.php) | `coupon_redemptions` | central (tenant_id nullable), trait | Cùng migration mở rộng billing |
| [PlatformSetting](../app/Models/PlatformSetting.php) | `platform_settings` | central (toàn cục), trait | Tạo ở [`2026_12_17_000004_create_platform_settings_and_templates.php`](../database/migrations/2026_12_17_000004_create_platform_settings_and_templates.php) |
| [PlatformSettingHistory](../app/Models/PlatformSettingHistory.php) | `platform_setting_histories` | central (toàn cục), trait | Cùng migration settings/templates |
| [Announcement](../app/Models/Announcement.php) | `announcements` | central (toàn cục), trait | Tạo ở [`2026_12_17_000005_create_support_and_announcement_tables.php`](../database/migrations/2026_12_17_000005_create_support_and_announcement_tables.php) |
| [AnnouncementDelivery](../app/Models/AnnouncementDelivery.php) | `announcement_deliveries` | central (tenant_id), trait | Cùng migration support/announcement |
| [SupportTicket](../app/Models/SupportTicket.php) | `support_tickets` | central (tenant_id), trait | Cùng migration support/announcement |
| [SupportTicketMessage](../app/Models/SupportTicketMessage.php) | `support_ticket_messages` | central (toàn cục), trait | Gắn với ticket central; không có cột tenant_id riêng |
| [FeatureFlag](../app/Models/FeatureFlag.php) | `feature_flags` | central (toàn cục), trait | Định nghĩa cờ toàn nền tảng |
| [SystemHealthSnapshot](../app/Models/SystemHealthSnapshot.php) | `system_health_snapshots` | central (toàn cục), trait | Tạo ở migration resources/flags/health/backups/support access |
| [SystemAlert](../app/Models/SystemAlert.php) | `system_alerts` | central (toàn cục), trait | Cùng migration |
| [BackupRun](../app/Models/BackupRun.php) | `backup_runs` | central (toàn cục), trait | Cùng migration |
| [PuckTemplate](../app/Models/PuckTemplate.php) | `puck_templates` | central (toàn cục), trait | `SoftDeletes`; tạo ở migration settings/templates |
| [PuckTemplateVersion](../app/Models/PuckTemplateVersion.php) | `puck_template_versions` | central (toàn cục), trait | Cùng migration settings/templates |
| [PuckComponent](../app/Models/PuckComponent.php) | `puck_components` | central (toàn cục), trait | Cùng migration settings/templates |
| [BankHubConnection](../app/Models/BankHubConnection.php) | `bank_hub_connections` | central (tenant_id unique), `getConnectionName()` | Cấu hình nhận tiền Bank Hub của shop; tạo ở [`2026_11_26_000001_create_bank_hub_connections_table.php`](../database/migrations/2026_11_26_000001_create_bank_hub_connections_table.php); service dùng `tenant('id')` để tìm |
| [PaymentNotification](../app/Models/PaymentNotification.php) | `payment_notifications` | central (tenant_id nullable), `getConnectionName()` | Hộp thư IPN trung tâm; `tenant_id` null nghĩa chưa gán shop (`scopeUnassigned`); tạo ở [`2026_12_19_010001_create_payment_notifications_table.php`](../database/migrations/2026_12_19_010001_create_payment_notifications_table.php) |

### 2.3 Phụ thuộc ngữ cảnh — bảng central nhưng model chưa pin central (2)

| Model | Bảng | Connection thực tế | Ghi chú |
|---|---|---|---|
| [App](../app/Models/App.php) | `apps` | theo `database.default` | Bảng tạo ở [`2026_10_13_032423_create_apps_table.php`](../database/migrations/2026_10_13_032423_create_apps_table.php) (central). Hiện được dùng ở route central `/api/apps/install` và SuperAdmin nên mặc định trỏ central; nếu gọi khi tenancy đang bật sẽ trỏ nhầm sang schema tenant |
| [AppInstallation](../app/Models/AppInstallation.php) | `app_installations` | theo `database.default` | Bảng central có `tenant_id`, tạo ở [`2026_10_13_032428_create_app_installations_table.php`](../database/migrations/2026_10_13_032428_create_app_installations_table.php); cùng lưu ý ngữ cảnh như `App` |

## 3. Model/không-model và bảng hạ tầng

| Bảng | Nơi tạo / phạm vi | Ghi chú |
|---|---|---|
| `domains` | central, [`2019_09_15_000020_create_domains_table.php`](../database/migrations/2019_09_15_000020_create_domains_table.php) | Model `Stancl\Tenancy\Database\Models\Domain` (central, `tenant_id`) là `tenancy.domain_model`; không nằm trong `app/Models` |
| `invoices` (central) | [`2026_10_12_174844_create_invoices_table.php`](../database/migrations/2026_10_12_174844_create_invoices_table.php) | Trùng tên bảng với tenant `invoices`. Model `App\Models\Invoice` là model tenant, không pin central; không nhầm với `PlatformInvoice` (`platform_invoices`). `InvoiceSchemaPlacementTest` chỉ kiểm tra reflection và nội dung migration, không phải kiểm tra runtime |
| `notification_logs`, `notification_templates` | central | Đã bị xóa bởi [`2026_11_23_000002_drop_zalo_notification_tables.php`](../database/migrations/2026_11_23_000002_drop_zalo_notification_tables.php) |
| `migrations`, `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs` | central, framework | Không có Eloquent model; [`config/queue.php`](../config/queue.php) pin kết nối `database` của queue, batch và failed job về connection central (`DB_QUEUE_CONNECTION ?: DB_CONNECTION`, `DB_CONNECTION`) |
| `order_notification_reads`, `order_notification_settings` | tenant, [`2026_12_03_000001_create_order_notification_reads_table.php`](../database/migrations/tenant/2026_12_03_000001_create_order_notification_reads_table.php), [`2026_12_04_000001_create_order_notification_settings_table.php`](../database/migrations/tenant/2026_12_04_000001_create_order_notification_settings_table.php) | Không có Model; truy vấn `DB::table(...)` trong [`OrderNotificationController.php`](../app/Http/Controllers/Api/Merchant/OrderNotificationController.php) |
| `invoice_number_sequences` | tenant, [`2026_12_19_030001_add_order_snapshot_to_invoices.php`](../database/migrations/tenant/2026_12_19_030001_add_order_snapshot_to_invoices.php) | Không có Model; truy vấn `DB::table(...)` trong [`OrderInvoiceService.php`](../app/Services/Invoices/OrderInvoiceService.php) |
| `migrations` (schema tenant) | tenant, do `tenants:migrate` chạy migration `database/migrations/tenant` | Bảng ledger của Laravel trong từng schema tenant, không phải bảng nghiệp vụ |

## 4. Ngoại lệ và ranh giới cần nhớ

- **Cùng số ID ở nhiều shop:** mỗi schema tenant có bảng và sequence riêng nên `id=1` (hoặc cùng id đặt tay) có thể tồn tại độc lập ở shop A và shop B; central dùng `tenant_id` kiểu chuỗi (mặc định UUID qua `UUIDGenerator`, test có thể dùng ID chuỗi cố định) để tham chiếu. Không dùng ID số tenant làm khóa chung giữa các schema.
- **`Review`** có cả tách schema lẫn `tenant_id` + global scope `BelongsToTenant`: khi query ngoài ngữ cảnh tenant, global scope vẫn áp `tenant_id` hiện tại nếu tenancy bật; cần test khi thay đổi model này.
- **`Invoice` và `PaymentNotice` là model tenant**, khác hoàn toàn `PlatformInvoice`, `PaymentNotification` (central). Tên bảng central `invoices` trùng với tenant `invoices` là điểm dễ nhầm khi tra DB trực tiếp.
- **`Customer` (tenant) vs `CustomerAccount`/`CustomerEmailOtp` (central):** hồ sơ khách trong shop ở schema shop; tài khoản/OTP đăng nhập ở central; `customers.customer_account_id` nối hai phía. Token Sanctum dùng `PersonalAccessToken` pin central kể cả khi actor là customer tenant.
- **`App`/`AppInstallation`:** bảng central nhưng model không pin central (khác 39 model central còn lại); chỉ đúng khi chạy trong ngữ cảnh central. Không dùng hai model này bên trong job/command đang initialize tenant nếu không chủ động chuyển ngữ cảnh central.
- **`Tenant::run` của package không có `try/finally`:** nếu callback ném lỗi, context chỉ được chuyển/end ở lần `tenancy()->initialize()` hoặc `end()` kế tiếp ([`TenantRun.php`](../vendor/stancl/tenancy/src/Database/Concerns/TenantRun.php)); các job/command tự quản lý ngữ cảnh trong repo dùng `try/finally` để tránh rò tenant sang xử lý tiếp theo.
- **SoftDeletes:** `Discount` (tenant); `Plan`, `PlatformInvoice`, `PuckTemplate` (central).
- **Không đổi namespace Model trong đợt này:** bảng trên chỉ là bản đồ tham chiếu, không sửa class, trait, kế thừa hay cấu hình connection.

## 5. Cách kiểm chứng queue, search_path và ID trùng

### Queue và worker

- Queue database ghi vào `jobs` central do [`config/queue.php`](../config/queue.php) pin connection, không có bảng `jobs` trong schema tenant. Khi tenancy đang bật, [`QueueTenancyBootstrapper.php`](../vendor/stancl/tenancy/src/Bootstrappers/QueueTenancyBootstrapper.php) thêm `tenant_id` vào payload; worker đọc payload để khởi tạo tenant cho từng job và trả lại trạng thái trước đó sau `JobProcessed`/`JobFailed`. [`GenerateProductEmbedding.php`](../app/Jobs/GenerateProductEmbedding.php) còn mang `tenantId` tường minh, tự `initialize` nếu cần và `end()` trong `finally` khi có job thật.
- Bằng chứng hiện có:
  - `ProductEmbeddingSyncTest::test_database_queue_connection_defaults_to_an_explicit_central_connection` chỉ kiểm tra cấu hình connection queue không phải `tenant`; các test cùng file kiểm tra dispatch job, retry và bỏ qua sync.
  - [`PostgresVectorTest.php`](../tests/Feature/Search/PostgresVectorTest.php) (opt-in `SEARCH_PG_TEST=1`, `SEARCH_PG_DATABASE` khớp `datn_search_test*`): `test_database_queue_roundtrip_stores_jobs_centrally_and_writes_only_the_tenant_vector` đã mở rộng: cùng `product_id` 930001 ở hai tenant A/B với nội dung và vector giả lập khác nhau; dispatch hai job vào `jobs` central có payload `tenant_id` theo thứ tự A rồi B; không có bảng `jobs` trong cả hai schema tenant; chạy hai lần `queue:work --once` trong cùng tiến trình PHP (cùng helper `runCentralWorker()`) cho job A rồi job B; sau **mỗi** lần worker kiểm tra `tenancy()->initialized === false` và `DB::getDefaultConnection()` trở về connection central; sau job A kiểm tra A có embedding/vector A còn B chưa có embedding và không bị ghi chéo; sau job B kiểm tra A giữ nguyên dữ liệu A, B có hash/vector B; xóa product A kiểm tra cascade chỉ xóa embedding A, bản ghi B còn nguyên. Các test `test_reindex_command_queues_embeddings_on_the_central_database`, retry và stale job vẫn giữ nguyên. Ca này dùng hai lần `queue:work --once`, không phải một worker daemon/loop dài.
- Ghi nhận kiểm chứng R6 (Codex): cả 6 ca trong `PostgresVectorTest` — gồm ca queue roundtrip mở rộng — đã chạy đạt trên PostgreSQL 18 disposable có `pgvector`; bản đồ không suy diễn thêm cho các bộ test PostgreSQL opt-in khác.

### `search_path` PostgreSQL

- `PostgreSQLSchemaManager::makeConnectionConfig()` đặt `search_path` bằng tên database tenant = `tenant` + `tenant_id` (cấu hình prefix `tenant`, suffix rỗng; xem [`PostgreSQLSchemaManager.php`](../vendor/stancl/tenancy/src/TenantDatabaseManagers/PostgreSQLSchemaManager.php)). Kết nối `tenant` được tạo lại khi initialize và purge khi end; default connection chuyển sang `tenant` rồi trả về central.
- Kiểm tra trực tiếp trong ngữ cảnh tenant: `SELECT current_schema()` phải trả tên schema (`tenant{id}`), `SELECT current_setting('data_directory')` vẫn là cluster test; ngoài ngữ cảnh tenant default connection là central và model central vẫn đọc `public` nhờ override `getConnectionName()`. Ngoài kiểm tra qua query, cần chứng minh API/model tenant không đọc được bản ghi của schema khác và model central vẫn ghi bảng central trong lúc tenancy bật.
- Bằng chứng hiện có:
  - [`SuperAdminPostgresIsolationTest.php`](../tests/Feature/SuperAdminPostgresIsolationTest.php) (opt-in `TENANTIFY_PG_ISOLATION=1`, tự khởi động cluster PostgreSQL 16+ dùng một lần trên loopback): `test_two_tenant_schemas_block_cross_access_and_same_owner_lifecycle_stays_scoped` kiểm tra tên schema `tenant{id}`, `current_schema()` trong `$tenant->run`, API admin/storefront không đọc/ghi chéo, subscription/status central cô lập theo shop.
  - [`PaymentPostgresTest.php`](../tests/Feature/Payments/PaymentPostgresTest.php) (opt-in `PAYMENT_PG_TEST=1`, `PAYMENT_PG_DATABASE` phải khớp `datn_payment_test*`, pgvector ở `public`): `test_fresh_migrations_cover_payment_tables_on_two_real_tenant_schemas` kiểm tra schema/`current_schema()` và cột; `test_same_order_id_expiry_refunds_ipn_notices_invoices_and_reconciliation_are_isolated` kiểm tra cùng ID giữa hai schema và callback IPN chỉ tác động đúng shop.
  - [`PostgresVectorTest.php`](../tests/Feature/Search/PostgresVectorTest.php) (opt-in `SEARCH_PG_TEST=1`, `SEARCH_PG_DATABASE` khớp `datn_search_test*`): `test_migration_and_vector_retrieval_are_isolated_across_two_tenant_schemas` và `test_search_services_isolate_tenants_and_match_accentless_keywords` kiểm tra `current_schema()`, `product_id` unique trong một schema và dữ liệu vector không lẫn giữa schema. Ca queue roundtrip mở rộng kiểm tra context central sau mỗi job bằng `tenancy()->initialized === false` và default connection central, không truy vấn SQL `search_path` sau khi `tenancy()->end()`.
  - [`VerifySitePageIsolation.php`](../app/Console/Commands/VerifySitePageIsolation.php) là command tự tạo hai schema tạm trên connection `pgsql`, chạy migration tenant, gán `search_path` thủ công và purge connection; cần PostgreSQL cấu hình sẵn, không dùng SQLite.
  - [`TenantDatabaseIsolationTest.php`](../tests/Feature/TenantDatabaseIsolationTest.php) chạy mặc định trên SQLite tạm (file DB riêng từng tenant, prefix `isolated_`, suffix `.sqlite`): chứng minh ranh giới truy cập giữa hai file DB và API, **không** chứng minh `search_path` PostgreSQL.
- [`SearchTenantIsolationTest.php`](../tests/Feature/Search/SearchTenantIsolationTest.php) dùng các connection SQLite in-memory tạo tay và `DB::setDefaultConnection`, kiểm tra service search/cache key theo tenant, không đi qua Stancl bootstrap schema. [`TenantAccessFlowTest.php`](../tests/Feature/TenantAccessFlowTest.php) tắt bootstrapper (`tenancy.bootstrappers = []`) nên chỉ kiểm tra membership/host-quyền, không phải cô lập schema; [`HostSeparationTest.php`](../tests/Feature/HostSeparationTest.php) chỉ kiểm tra host/middleware.

### ID trùng và cô lập bản ghi

- Vì mỗi schema có bảng/sequence riêng, đặt cùng ID ở hai schema phải cho phép cả hai tồn tại; trong ngữ cảnh shop A, truy vấn theo ID đó chỉ thấy dữ liệu A; cập nhật/xóa theo ID B từ shop A phải không tác động gì; ở central, các bảng `tenant_id` phải lọc đúng chuỗi tenant.
- Bằng chứng hiện có:
  - `PaymentPostgresTest::test_same_order_id_expiry_refunds_ipn_notices_invoices_and_reconciliation_are_isolated` cố ý dùng cùng `order_id` 880001/880002/880003 và `refund_id` bằng nhau ở hai schema; kiểm tra số tiền/sự kiện đơn của A và B độc lập, IPN của A không đổi trạng thái B.
  - `SuperAdminPostgresIsolationTest` dùng ID khác nhau (`910001`, `910002`) để kiểm tra API A không đọc/ghi được bản ghi B (404) và ngược lại; `TenantDatabaseIsolationTest` dùng SQLite tạm với ID khác nhau để kiểm tra không lộ bản ghi giữa file DB.
  - `PostgresVectorTest` kiểm tra `product_id` unique trong từng schema; ca queue roundtrip mở rộng dùng cùng `product_id` 930001 ở hai tenant với nội dung khác, chạy worker A rồi B trong cùng tiến trình PHP và kiểm tra sau mỗi job không ghi chéo, context central được khôi phục; xóa product A không xóa embedding B.
- Ca queue roundtrip mở rộng ở trên là kiểm chứng tự động cho cùng `product_id` 930001 trên hai schema PostgreSQL thật (A/B): cùng ID tồn tại ở cả hai schema nên cập nhật theo key trong context shop B tác động đúng một dòng local của B và giữ nguyên bản ghi shop A; số dòng bị tác động bằng 0 chỉ đúng khi ID không tồn tại trong schema hiện tại.

### Giới hạn bằng chứng

- Ba bộ PostgreSQL (`SuperAdminPostgresIsolationTest`, `PaymentPostgresTest`, `PostgresVectorTest`) mặc định bị `markTestSkipped` khi thiếu biến môi trường opt-in; `composer test` mặc định trên SQLite không chứng minh `search_path`/queue PostgreSQL. Không dùng tunnel, DB dùng chung hoặc dữ liệu thật; các test tự kiểm tra loopback, tên DB test và pgvector trước khi chạy.
- Bản đồ được đối chiếu với code/config/migration/test tại backend `b3ef2e7`. Theo ghi nhận của Codex ở R6, cả 6 ca `PostgresVectorTest` chạy đạt trên PostgreSQL 18 disposable có pgvector; các bộ PostgreSQL opt-in khác (`SuperAdminPostgresIsolationTest`, `PaymentPostgresTest`) chưa được suy diễn là đã chạy từ kết quả này.
- Ca queue roundtrip mở rộng đã phủ worker A → B trong cùng tiến trình test (hai lần `queue:work --once`) và khôi phục context central sau mỗi job qua `tenancy()->initialized === false` và default connection central. Tuy nhiên bộ test chưa khẳng định trực tiếp giá trị SQL `search_path` sau khi `tenancy()->end()`; các kiểm tra `current_schema()` hiện có được thực hiện trong lúc tenant context đang bật (`$tenant->run`/tenant request).
