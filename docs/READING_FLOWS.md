# Hướng dẫn đọc luồng backend (sau R1–R5)

Tài liệu dành cho người mới đọc repo `backend/`: đi từ route tới middleware, request, controller, service, dữ liệu và test cho bảy luồng chính. Đường dẫn đã đối chiếu với cây mã sau R1–R5 (controller/request tách theo người gọi, service gom theo nghiệp vụ).

- [README](../README.md) — điểm bắt đầu ngắn gọn.
- [GUIDE_DOC_CODE.md](GUIDE_DOC_CODE.md) — lộ trình đọc chung, tenancy và danh sách câu hỏi trọng tâm.
- [database_schema.md](database_schema.md) — schema `public` và `tenant{id}`.
- [MODEL_SCHEMA_MAP.md](MODEL_SCHEMA_MAP.md) — bản đồ Model → bảng → connection/tenant (bổ sung ở R6).
- [refactor-conventions.md](refactor-conventions.md) — envelope `{data, meta}` và các payload phẳng.
- [BACKEND_REFACTOR_MAP.md](BACKEND_REFACTOR_MAP.md) — bảng đối chiếu **lịch sử** tại `42c45cd` (tên cũ → tên mới), không dùng làm đường dẫn hiện tại.
- [architecture.svg](architecture.svg) — sơ đồ kiến trúc tổng quát.

## 1. Sơ đồ kiến trúc

```text
                         [ VIEW: Next.js ]
   Storefront + merchant admin                 Super Admin portal
   (root host / tenant host)                   (platform host)
              │ REST JSON + Sanctum                    │ REST JSON
              └───────────────────┬────────────────────┘
                                  ▼
                         [ ROUTES ]
   routes/api.php      → /api/auth/*, /api/subscription/*, /api/admin/*,
                         /api/superadmin/*, /api/webhooks/sepay-bank-hub,
                         /api/webhooks/sepay-saas, /api/apps/install
   routes/admin.php    → các route merchant admin dưới prefix /api/admin
   routes/tenant.php   → API storefront/customer dưới prefix /api (tenant host)

                         [ MIDDLEWARE ]
   Central/admin : host.scope:admin → auth:sanctum → token.actor:merchant →
                   InitializeTenancyForAdmin → EnforceSupportAccess →
                   platform.maintenance:merchant_admin → tenant.writable →
                   tenant.role:owner,admin,staff → tenant.permission:* / tenant.role:*
   Storefront    : api → UseRequestedTenantHost → InitializeTenancyByDomain →
                   PreventAccessFromCentralDomains → platform.maintenance:storefront →
                   tenant.open / throttle / auth:sanctum → customer.auth
   Super Admin   : host.scope:platform → auth:sanctum → token.actor:merchant →
                   superadmin → platform.permission:*

                         [ HTTP LAYER ]
   Http/Controllers/Api/
   ├── SuperAdmin/   quản trị nền tảng
   ├── Merchant/     owner/staff làm việc trong shop (/api/admin)
   ├── Storefront/   khách vãng lai + customer (tenant host)
   ├── Tenant/       controller dùng chung còn giữ lại (Invoice, PaymentNotice,
   │                 TenantCategory, TenantAdmin)
   └── *.php         AuthController, BankHubIpnController, VNPayCallbackController,
                     MerchantStoreController, SaasWebhookController, ...
   Http/Requests/{Api,SuperAdmin,Merchant,Tenant}/ + Http/Resources/ + Responses/ApiResponse

                         [ SERVICE LAYER ]
   Services/{Catalog,SitePage,Checkout,Payment,Inventory,Returns,Orders,Invoices,
             Platform,Search,Subscription,Tenant,Customer}/

                         [ DATA LAYER ]
   Central (schema public)        ← tenancy bootstrapper →   Tenant (schema tenant{id})
   Tenant, Domain, User,                                     Category, Product, ProductVariant,
   UserTenant, Plan, Subscription,                           Cart, Order, SitePage, BankHubPayment,
   CustomerAccount, BankHubConnection,                       InventoryLevel, ... (không có tenant_id)
   PaymentNotification, PlatformInvoice...
```

Chi tiết bytes/schema từng bảng xem [database_schema.md](database_schema.md) và [MODEL_SCHEMA_MAP.md](MODEL_SCHEMA_MAP.md).

## 2. Bản đồ đường dẫn sau R1–R5

### 2.1 Service theo nghiệp vụ

Các service đã đổi đường dẫn (8 path trong bảng đối chiếu) và các lớp tách thêm trong R1–R3:

| Nhóm | Lớp chính |
|---|---|
| `Services/Catalog/` | `ProductService` (mới, R1), `ProductVariantService` (từ `Tenant/`) |
| `Services/SitePage/` | `SitePageService`, `SitePageTheme`, `SitePageDiff` (từ `Tenant/`), `SitePageValidator` (mới, R2), `SitePageMedia` (mới, R2) |
| `Services/Checkout/` | `QuoteService`, `OrderPlacementService`, `CheckoutSubmissionService`, `CheckoutPricing`, `DiscountService`, `ShippingPolicy`, `TaxProfile` |
| `Services/Payment/` | `BankHubService` (từ `Services/`), `VNPayService` (từ `Services/`), `BankHubIpnSettlementService` (R3), `VNPaySettlementService` (R3) |
| `Services/Inventory/` | `InventoryService` (từ `Services/`) |
| `Services/Returns/` | `ReturnService` (từ `Services/`) |
| `Services/Orders/` | `OrderLifecycleService`, `OrderRefundService`, `CodCollectionService`, `CodSettlementService`, `PaymentNoticeService`, `PaymentReportService`, `BankHubPaymentExpiryService` |
| `Services/Search/`, `Services/Invoices/`, `Services/Platform/`, `Services/Subscription/`, `Services/Tenant/`, `Services/Customer/` | Giữ nguyên nhóm, chỉ cập nhật import sang các path mới |

### 2.2 Controller đổi tên (36 file) và request đổi tên (4 file)

Đây là đủ 36 controller rời `app/Http/Controllers/Api/Tenant/`:

| Cũ (`Api/Tenant/`) | Mới (`Api/…`) |
|---|---|
| `AdminAccessController` | `Merchant/AdminAccessController` |
| `BankHubCheckoutController` | `Storefront/BankHubCheckoutController` |
| `BankHubConnectionController` | `Merchant/BankHubConnectionController` |
| `CodSettlementController` | `Merchant/CodSettlementController` |
| `CustomerAccountController` | `Storefront/CustomerAccountController` |
| `CustomerAuthController` | `Storefront/CustomerAuthController` |
| `CustomerController` | `Merchant/CustomerController` |
| `DashboardController` | `Merchant/DashboardController` |
| `DiscountController` | `Merchant/DiscountController` |
| `FulfillmentController` | `Merchant/FulfillmentController` |
| `InventoryController` | `Merchant/InventoryController` |
| `LocationController` | `Merchant/LocationController` |
| `OrderNotificationController` | `Merchant/OrderNotificationController` |
| `OrderRefundController` | `Merchant/OrderRefundController` |
| `PaymentReconciliationController` | `Merchant/PaymentReconciliationController` |
| `PaymentReportController` | `Merchant/PaymentReportController` |
| `PaymentResumeController` | `Storefront/PaymentResumeController` |
| `ProductSpecTemplateController` | `Merchant/ProductSpecTemplateController` |
| `ReturnController` | `Merchant/ReturnController` |
| `SitePageAdminController` | `Merchant/SitePageAdminController` |
| `SitePageController` | `Storefront/SitePageController` |
| `TenantAdminOrderController` | `Merchant/OrderController` |
| `TenantAdminProductController` | `Merchant/ProductController` |
| `TenantAdminReviewController` | `Merchant/ReviewController` |
| `TenantAnnouncementController` | `Merchant/AnnouncementController` |
| `TenantAttributeController` | `Merchant/AttributeController` |
| `TenantCartController` | `Storefront/CartController` |
| `TenantCheckoutController` | `Storefront/CheckoutController` |
| `TenantInfoController` | `Storefront/InfoController` |
| `TenantMediaController` | `Merchant/MediaController` |
| `TenantProductController` | `Storefront/ProductController` |
| `TenantReviewController` | `Storefront/ReviewController` |
| `TenantStaffController` | `Merchant/StaffController` |
| `TenantStaffInvitationController` | `Merchant/StaffInvitationController` |
| `TenantSubscriptionController` | `Merchant/SubscriptionController` |
| `TenantSupportTicketController` | `Merchant/SupportTicketController` |

- 4 controller **giữ** trong `Api/Tenant/`: `InvoiceController`, `PaymentNoticeController`, `TenantCategoryController`, `TenantAdminController` (R0 không thấy route trực tiếp).
- 4 request **chuyển** từ `Http/Requests/Tenant/` sang `Http/Requests/Merchant/`: `StoreProductRequest`, `StoreProductVariantRequest`, `UpdateProductRequest`, `UpdateProductVariantRequest`. Các request còn lại vẫn ở `Http/Requests/Tenant/` (dùng chung hoặc chưa phân loại).
- Controller ở `Api/` không đổi: `AuthController`, `BankHubIpnController`, `MerchantStoreController`, `MerchantSubscriptionInvoiceController`, `SaasWebhookController`, `StaffInvitationAcceptanceController`, `SubscriptionController`, `AppInstallController`. `Api/VNPayCallbackController` là controller mới tách ở R3.
- Controller `Api/SuperAdmin/*` giữ nguyên; `routes/admin.php` trỏ sang nhóm `Merchant/*`, `routes/tenant.php` trỏ sang nhóm `Storefront/*` (URL, method, tên route và middleware không đổi).

Bảng đối chiếu 364 file lịch sử: [BACKEND_REFACTOR_MAP.md](BACKEND_REFACTOR_MAP.md).

## 3. Bảy luồng đọc code

Quy ước: "stack admin" là nhóm middleware ở [routes/api.php](../routes/api.php) cho prefix `/api/admin`:

```text
host.scope:admin → auth:sanctum → token.actor:merchant → InitializeTenancyForAdmin
→ EnforceSupportAccess → platform.maintenance:merchant_admin → tenant.writable
→ tenant.role:owner,admin,staff → (middleware của từng route)
```

"Stack storefront" là nhóm middleware ở [routes/tenant.php](../routes/tenant.php) cho prefix `/api`:

```text
api → UseRequestedTenantHost → InitializeTenancyByDomain → PreventAccessFromCentralDomains
→ platform.maintenance:storefront → (tenant.open / throttle / auth:sanctum + customer.auth)
```

### 3.1 Tạo cửa hàng

- **Route:** `POST /api/auth/stores` ([routes/api.php](../routes/api.php)); quản lý cửa hàng đã có: `GET/PATCH/DELETE /api/auth/stores[/{storeId}]`.
- **Middleware:** `host.scope:admin`, `auth:sanctum`, `token.actor:merchant` (group `/api/auth`).
- **Request:** [`StoreCreationRequest`](../app/Http/Requests/Api/StoreCreationRequest.php) — `store_id`, `domain`, `store_name`.
- **Controller:** [`AuthController::createStore`](../app/Http/Controllers/Api/AuthController.php).
- **Service/side effect:**
  - [`SubscriptionService::canProvisionStore`](../app/Services/Subscription/SubscriptionService.php) kiểm tra có gói chưa gắn shop còn hiệu lực; thiếu trả `402` với `code=subscription_required`.
  - [`TenantPoolService::claim`](../app/Services/Tenant/TenantPoolService.php) claim tenant `pool` cũ nhất trong transaction central (`lockForUpdate`), gán domain `<slug>.<root_domain>`, tạo `UserTenant` role `owner`, đổi `status` sang `active`. Hết pool thì `createFresh` tạo tenant mới rồi chạy pipeline migrate/seed của `stancl/tenancy` ([`TenancyServiceProvider`](../app/Providers/TenancyServiceProvider.php)).
  - [`SubscriptionService::attachTenant`](../app/Services/Subscription/SubscriptionService.php) gắn `subscriptions.tenant_id`, ghi `platform_invoices` nếu gói trả phí đang `active`.
  - [`TenantStoreUrl::forTenant`](../app/Support/TenantStoreUrl.php) tạo `meta.store_url`.
  - [`SubscriptionController`](../app/Http/Controllers/Api/SubscriptionController.php) là nơi mở trial/subscribe trước khi tạo shop.
- **Dữ liệu:** central `tenants`, `domains`, `user_tenants` (owner), `subscriptions`, `platform_invoices`; pipeline tenant tạo schema `tenant{id}` và seed 1 sản phẩm mẫu + 6 trang Puck (`SeedTenantSampleStore`, `SeedTenantSitePages`). Lỗi trùng domain giữ tenant pool ở trạng thái `pool`.
- **Response:** `201` `TenantResource` + `meta.store_url`; `402` nếu thiếu gói.
- **Test:** [`StoreCreationPoolTest`](../tests/Feature/StoreCreationPoolTest.php) (`test_store_is_claimed_from_the_pool`, `test_domain_conflict_keeps_the_pool_tenant_available`, `test_claim_returns_null_when_the_pool_is_empty`, `test_store_creation_requires_authentication`, `test_provisioning_rejects_reserved_central_domains`); [`StoreCreationFallbackTest`](../tests/Feature/StoreCreationFallbackTest.php) (`test_store_creation_falls_back_to_a_fresh_seeded_tenant_when_the_pool_is_empty`); [`SubscriptionFlowTest`](../tests/Feature/SubscriptionFlowTest.php); [`AuthSubscriptionContractTest`](../tests/Feature/Contract/AuthSubscriptionContractTest.php); [`MerchantStoreManagementContractTest`](../tests/Feature/Contract/MerchantStoreManagementContractTest.php) cho đổi tên/xóa shop thuộc owner.

### 3.2 Phân quyền

- **Route & middleware:**
  - `GET /api/admin/access-context` — stack admin, không thêm permission.
  - `GET/PUT/DELETE /api/admin/staff...` và `.../staff/invitations...` — stack admin + `tenant.permission:staff.manage`.
  - `POST /api/auth/staff-invitations/accept` — `host.scope:auth` ([routes/api.php](../routes/api.php)).
  - Mọi route admin khác dùng `tenant.permission:<permission>` hoặc `tenant.role:<roles>` ([routes/admin.php](../routes/admin.php)).
- **Request:** [`StoreStaffInvitationRequest`](../app/Http/Requests/Tenant/StoreStaffInvitationRequest.php), [`UpdateStaffMemberRequest`](../app/Http/Requests/Tenant/UpdateStaffMemberRequest.php), [`StaffInvitationAcceptRequest`](../app/Http/Requests/Api/StaffInvitationAcceptRequest.php).
- **Controller:**
  - [`Merchant/AdminAccessController::show`](../app/Http/Controllers/Api/Merchant/AdminAccessController.php) trả role, `permissions`, `stores` (kèm `groups` theo membership) và thông tin phiên support/suspended.
  - [`Merchant/StaffController`](../app/Http/Controllers/Api/Merchant/StaffController.php) (`index`, `update`, `destroy`) và [`Merchant/StaffInvitationController`](../app/Http/Controllers/Api/Merchant/StaffInvitationController.php) (`index`, `store`, `resend`, `revoke`).
  - [`Api/StaffInvitationAcceptanceController::__invoke`](../app/Http/Controllers/Api/StaffInvitationAcceptanceController.php).
- **Service/quy tắc:**
  - [`InitializeTenancyForAdmin`](../app/Http/Middleware/InitializeTenancyForAdmin.php) chọn membership theo `X-Tenant-Id` hoặc membership đầu tiên, khởi tạo tenant và luôn `tenancy()->end()` trong `finally`; hỗ trợ `X-Support-Session`.
  - [`CheckTenantPermission`](../app/Http/Middleware/CheckTenantPermission.php) (alias `tenant.permission`) và [`CheckTenantRole`](../app/Http/Middleware/CheckTenantRole.php) (alias `tenant.role`) đọc membership đã resolve, so với quyền hiệu lực.
  - [`UserTenant::effectivePermissions`](../app/Models/UserTenant.php): `owner`/`admin` lấy `*` từ [`config/tenant_permissions.php`](../config/tenant_permissions.php); `staff` có `permissions` tường minh (kể cả `[]`) dùng đúng mảng đó; `permissions = null` fallback allowlist role.
  - [`StaffPermissionCatalog`](../app/Support/StaffPermissionCatalog.php) quy đổi `groups` ↔ permissions; lời mời kiểm quota `staff` qua [`QuotaService::assertWithin`](../app/Services/Platform/QuotaService.php); acceptance lock `staff_invitations`, tạo/dùng `User`, tạo `UserTenant` role `staff`, đánh dấu `accepted_at`, cấp token Sanctum.
  - `RestrictTokenActor` (`token.actor`) và `AuthenticateCustomer` (`customer.auth`) tách actor merchant/customer.
- **Dữ liệu:** central `user_tenants` (role, permissions), `staff_invitations` (`token_hash`, hạn 72 giờ), `users`; tenant `tenant()` lấy từ middleware, không lấy từ header do client tự chọn ngoài luồng admin đã xác thực.
- **Test:** [`StaffInvitationFlowTest`](../tests/Feature/StaffInvitationFlowTest.php) (`test_staff_groups_cover_the_staff_allowlist_exactly`, `test_invitation_stays_pending_without_creating_a_membership`, `test_accept_creates_the_membership_exactly_once_with_selected_permissions`, `test_owner_updates_staff_permissions_but_staff_cannot_manage_membership`, `test_invitations_and_memberships_are_scoped_to_the_current_tenant`, `test_explicit_empty_permissions_never_fall_back_to_the_role_allowlist`); [`TenantAccessFlowTest`](../tests/Feature/TenantAccessFlowTest.php); [`AdminAccessContractTest`](../tests/Feature/Contract/AdminAccessContractTest.php); [`StaffContractTest`](../tests/Feature/Contract/StaffContractTest.php); [`HostSeparationTest`](../tests/Feature/HostSeparationTest.php).

### 3.3 Sản phẩm (Catalog)

- **Route & middleware:**
  - `GET /api/admin/products`, `GET /api/admin/products/{product}` — stack admin + `tenant.permission:products.view`.
  - `POST /api/admin/products` — stack admin + `tenant.permission:products.create`.
  - `PUT/PATCH /api/admin/products/{product}`, `POST /api/admin/products/{id}/variants`, `PUT /api/admin/products/{id}/variants/{variantId}`, `POST/PATCH/DELETE /api/admin/products/{id}/images...` — stack admin + `tenant.permission:products.update`.
  - `DELETE /api/admin/products/{product}`, `DELETE /api/admin/products/{id}/variants/{variantId}` — stack admin + `tenant.permission:products.delete`.
  - Storefront: `GET /api/products`, `GET /api/products/{identifier}` — stack storefront.
- **Request:** [`Merchant/StoreProductRequest`](../app/Http/Requests/Merchant/StoreProductRequest.php), [`Merchant/UpdateProductRequest`](../app/Http/Requests/Merchant/UpdateProductRequest.php), [`Merchant/StoreProductVariantRequest`](../app/Http/Requests/Merchant/StoreProductVariantRequest.php), [`Merchant/UpdateProductVariantRequest`](../app/Http/Requests/Merchant/UpdateProductVariantRequest.php); ảnh dùng `AssignProductImageRequest`/`UpdateProductImageRequest` trong `Http/Requests/Tenant/`.
- **Controller:**
  - [`Merchant/ProductController::store`](../app/Http/Controllers/Api/Merchant/ProductController.php) nhận request, gọi `ProductService::create`, trả `201` `ProductResource` trong envelope.
  - `update`, `storeVariant`, `updateVariant`, `destroy`, `destroyVariant` gọi service tương ứng hoặc transaction ngắn; `index/show` truy vấn catalog và nạp quan hệ.
  - [`Merchant/MediaController`](../app/Http/Controllers/Api/Merchant/MediaController.php) gắn/xóa ảnh sản phẩm; [`Storefront/ProductController`](../app/Http/Controllers/Api/Storefront/ProductController.php) đọc công khai.
- **Service:**
  - [`ProductService::create`](../app/Services/Catalog/ProductService.php): tạo slug duy nhất (thêm hậu tố `-1`, `-2`...), lấy tenant, gọi `QuotaService::enforce($tenant, 'products', 1, $create)`. Bên trong callback là `DB::transaction` tạo `Product` + từng variant qua [`ProductVariantService::createVariantForProduct`](../app/Services/Catalog/ProductVariantService.php); sau thành công `StorefrontCache::invalidate()`.
  - `ProductService::update`: cập nhật product, `ProductVariantService::syncVariantsFromPayload` hoặc `syncDefaultVariantPrice` cho sản phẩm một biến thể mặc định, xóa storefront cache, dispatch `GenerateProductEmbedding::dispatchForTenant` nếu payload có `variants`.
  - [`ProductVariantService`](../app/Services/Catalog/ProductVariantService.php): tạo variant, đồng bộ `variant_attribute_values`/`options_summary`, kiểm tra SKU trùng theo tenant.
  - [`QuotaService::enforce`](../app/Services/Platform/QuotaService.php): transaction trên connection central, `Tenant::query()->whereKey(...)->lockForUpdate()`, gọi `assertWithin` (đọc `limitsForTenant` từ plan/override và đếm `products` trong schema tenant), rồi mới chạy callback ghi sản phẩm.
- **Dữ liệu:** tenant `products`, `product_variants`, `variant_attribute_values`, `product_images`, `media`; global scope theo schema của tenant hiện tại.
- **Test:** [`ProductAdminContractTest`](../tests/Feature/Contract/ProductAdminContractTest.php) (`test_store_returns_the_product_in_data`, `test_store_suffixes_duplicate_slugs`, `test_store_rolls_back_product_and_keeps_storefront_cache_when_variant_fails`, `test_duplicate_sku_inside_the_payload_is_rejected_on_store`, `test_duplicate_sku_is_rejected_on_variant_store`, `test_update_variant_ignores_its_own_sku`, `test_store_variant_returns_the_variant_in_data`, `test_simple_product_keeps_its_default_variant_price_in_sync`); [`CatalogApiTest`](../tests/Feature/CatalogApiTest.php); [`StorefrontProductContractTest`](../tests/Feature/Contract/StorefrontProductContractTest.php); [`MediaApiTest`](../tests/Feature/MediaApiTest.php); [`ProductEmbeddingSyncTest`](../tests/Feature/Search/ProductEmbeddingSyncTest.php); quota sản phẩm được kiểm ở [`SuperAdminDomainsTemplatesResourcesTest::test_resource_quotas_overrides_feature_flag_priority_and_downgrade_keeps_data`](../tests/Feature/SuperAdminDomainsTemplatesResourcesTest.php) và `test_quotas_are_enforced_on_real_writes_for_staff_media_and_domains`.

### 3.4 Giỏ hàng và checkout

- **Route & middleware:**
  - `GET /api/cart`, `POST /api/cart/items`, `PUT /api/cart/items/{itemId}`, `DELETE /api/cart/items/{itemId}` — stack storefront; các thao tác ghi thêm `tenant.open`.
  - `POST /api/checkout/quote` — stack storefront + `throttle:checkout-quote`, `tenant.open`.
  - `POST /api/checkout` — stack storefront + `throttle:checkout`, `tenant.open`.
  - `GET /api/orders/{orderNumber}` — stack storefront (tra cứu đơn).
  - `POST /api/customer/orders/{id}/payment/resume` — `auth:sanctum`, `customer.auth` (nhóm `/api/customer`).
- **Request:** [`AddCartItemRequest`](../app/Http/Requests/Tenant/AddCartItemRequest.php), [`UpdateCartItemRequest`](../app/Http/Requests/Tenant/UpdateCartItemRequest.php), [`QuoteRequest`](../app/Http/Requests/Tenant/QuoteRequest.php), [`PlaceOrderRequest`](../app/Http/Requests/Tenant/PlaceOrderRequest.php).
- **Controller:**
  - [`Storefront/CartController`](../app/Http/Controllers/Api/Storefront/CartController.php) (`show`, `addItem`, `updateItem`, `removeItem`) kiểm tồn qua `InventoryService::availableFor`, đọc/ghi `carts`/`cart_items` theo `X-Cart-Session` hoặc `session_id`.
  - [`Storefront/CheckoutController`](../app/Http/Controllers/Api/Storefront/CheckoutController.php): `quote`, `placeOrder`, `showOrder`. `placeOrder` xác định customer nếu có bearer token hợp lệ, gọi `CheckoutSubmissionService::scopeHash/requestHash/begin`, xử lý replay/conflict/in-progress, tìm quote còn hiệu lực, gọi `OrderPlacementService::place`, trả `201` `OrderResource` (kèm `meta.bank_hub_payment_token` nếu `banking`) hoặc lỗi `409`/`422` đúng hợp đồng; queue `OrderConfirmationMail` nếu có email.
  - [`Storefront/PaymentResumeController::store`](../app/Http/Controllers/Api/Storefront/PaymentResumeController.php) xoay token thanh toán cho customer sở hữu đơn.
- **Service:**
  - [`QuoteService::compute/persist/findUsable/present`](../app/Services/Checkout/QuoteService.php): tính giá từ giá variant hiện tại, coupon, shipping, tax; tạo fingerprint; lưu `checkout_quotes`/`checkout_quote_lines` với token hash và TTL 30 phút.
  - [`CheckoutSubmissionService::begin/complete/release`](../app/Services/Checkout/CheckoutSubmissionService.php): khóa chống lặp theo `scope_hash` duy nhất (tenant + actor + session + `Idempotency-Key`), phát hiện `request_hash` khác (409 conflict), chặn đang xử lý (409 in-progress), replay trả đơn cũ.
  - [`OrderPlacementService::place`](../app/Services/Checkout/OrderPlacementService.php): một `DB::transaction` khóa cart `lockForUpdate`, tính lại quote, kiểm quote stale, kiểm điều kiện Bank Hub trước khi ghi, tạo/khớp customer, gọi [`InventoryService::reserve`](../app/Services/Inventory/InventoryService.php) cho từng dòng, tạo `Order`/`OrderItem`, `DiscountRedemption`, cập nhật quote `confirmed`, tạo `BankHubPayment` nếu banking, xóa cart, cập nhật `checkout_submissions` thành `completed`; lỗi sẽ rollback toàn bộ.
- **Dữ liệu:** tenant `carts`, `cart_items`, `checkout_quotes`, `checkout_quote_lines`, `checkout_submissions`, `orders`, `order_items`, `discount_redemptions`, `customers`, `inventory_levels`, `inventory_reservations`, `bank_hub_payments`; token customer dùng `customer_accounts` central nhưng đơn/cart nằm trong schema tenant.
- **Test:** [`CheckoutCartFlowTest`](../tests/Feature/CheckoutCartFlowTest.php) (`test_duplicate_checkout_with_same_idempotency_key_creates_one_order_and_deducts_stock_once`, `test_distinct_guest_sessions_with_same_idempotency_key_receive_their_own_orders`, `test_checkout_uses_current_variant_price_creates_order_deducts_stock_and_clears_cart`, `test_insufficient_stock_checkout_leaves_no_order_or_stock_deduction`, `test_customer_token_from_another_tenant_is_forbidden_and_creates_no_order`); [`CheckoutQuoteContractTest`](../tests/Feature/Contract/CheckoutQuoteContractTest.php); [`CheckoutDiscountQuoteTest`](../tests/Feature/Contract/CheckoutDiscountQuoteTest.php); [`CheckoutQuoteStaleTest`](../tests/Feature/Contract/CheckoutQuoteStaleTest.php); [`InventoryTruthTest`](../tests/Feature/InventoryTruthTest.php); [`OrderContractTest`](../tests/Feature/Contract/OrderContractTest.php); [`CartContractTest`](../tests/Feature/Contract/CartContractTest.php); [`PaymentExpiryAndResumeTest`](../tests/Feature/PaymentExpiryAndResumeTest.php).

### 3.5 Thanh toán (Bank Hub, VNPay legacy, đối soát)

- **Luồng liên kết ngân hàng (merchant):**
  - `GET /api/admin/payments/sepay-bank-hub`, `POST /api/admin/payments/sepay-bank-hub/link` (`throttle:5,1`) — stack admin + `tenant.role:owner`.
  - Controller [`Merchant/BankHubConnectionController`](../app/Http/Controllers/Api/Merchant/BankHubConnectionController.php) (`show`, `link`) → [`Payment/BankHubService`](../app/Services/Payment/BankHubService.php) (`enabled`, `connection`, `syncAccount`, `startLink`, gọi HTTP sandbox); dữ liệu central `bank_hub_connections`. Test: [`BankHubCheckoutTest::test_staff_cannot_manage_bank_hub`](../tests/Feature/BankHubCheckoutTest.php), [`PaymentOperationsPermissionTest`](../tests/Feature/Contract/PaymentOperationsPermissionTest.php).
- **Luồng hiển thị QR / trạng thái / mô phỏng (storefront):**
  - `GET /api/checkout/sepay-bank-hub`, `GET /api/checkout/sepay-bank-hub/status`, `POST /api/checkout/sepay-bank-hub/simulate` (`throttle:bank-hub-simulate`) — stack storefront.
  - Controller [`Storefront/BankHubCheckoutController`](../app/Http/Controllers/Api/Storefront/BankHubCheckoutController.php) (`availability`, `status`, `simulate`) → `BankHubService::available/eligibleConnection/simulate`; dữ liệu tenant `bank_hub_payments` (snapshot `account_xid`, `bank_bin`, `account_number`, `amount_vnd`, `transfer_code`, `token_hash`, `transaction_id`, `paid_at`) và `orders`. `simulate` chỉ đặt trạng thái mô phỏng và trả `202`; **chỉ IPN provider** mới đánh dấu đơn `paid`.
- **Luồng IPN Bank Hub (central → tenant):**
  - `POST /api/webhooks/sepay-bank-hub` trong [routes/api.php](../routes/api.php), không có middleware tenant; controller [`Api/BankHubIpnController::__invoke`](../app/Http/Controllers/Api/BankHubIpnController.php) kiểm `enabled`, header `Authorization: Apikey <ipn_key>`, validate payload, gọi [`Payment/BankHubIpnSettlementService::settle`](../app/Services/Payment/BankHubIpnSettlementService.php).
  - Service tìm shop từ `transfer_code` (`BH<connectionId>X<hex>`) trong `content`/`payment_code`, ghi central `payment_notifications` bằng `createOrFirst(provider, transaction_id)` để chống trùng, rồi `$tenant->run()` mở transaction tenant khóa `bank_hub_payments` và `orders` (`lockForUpdate`). Chỉ mark `paid` khi khớp tài khoản (`account_xid` + `account_number`), số tiền nguyên VND, chưa hết hạn, đơn `banking` đang `pending`; ghi `payment_events`, gọi `PaymentNoticeService::notify`, xóa `DashboardCache`; các trường hợp lệch/đối thủ ghi `payment_reconciliations` thay vì đánh paid.
- **Luồng VNPay legacy:**
  - `GET`/`POST /api/checkout/vnpay-callback` — stack storefront (giữ phẳng JSON); controller [`Api/VNPayCallbackController::__invoke`](../app/Http/Controllers/Api/VNPayCallbackController.php) → [`Payment/VNPayService`](../app/Services/Payment/VNPayService.php) (`verifyResponse`) + [`Payment/VNPaySettlementService`](../app/Services/Payment/VNPaySettlementService.php) (`settle`, `recordReconciliation`), khóa `orders`, trả replay/duplicate theo hợp đồng.
- **Đối soát, báo cáo, hoàn tiền, COD (merchant):**
  - `GET/PATCH /api/admin/payment-reconciliations...` — stack admin + `tenant.permission:orders.view` / `orders.update_status`; controller [`Merchant/PaymentReconciliationController`](../app/Http/Controllers/Api/Merchant/PaymentReconciliationController.php); dữ liệu tenant `payment_reconciliations`, `payment_reconciliation_audits`.
  - `GET /api/admin/payment-notices` (tenant permission `orders.view`) và `GET /api/customer/payment-notices` (customer auth) — controller dùng chung [`Tenant/PaymentNoticeController`](../app/Http/Controllers/Api/Tenant/PaymentNoticeController.php); `GET /api/admin/payment-report[/export]` — [`Merchant/PaymentReportController`](../app/Http/Controllers/Api/Merchant/PaymentReportController.php) (`tenant.role:owner,admin`).
  - `GET /api/admin/refunds`, `POST /api/admin/orders/{id}/refunds`, `POST /api/admin/refunds/{id}/approve|reject|confirm` — [`Merchant/OrderRefundController`](../app/Http/Controllers/Api/Merchant/OrderRefundController.php) → [`Orders/OrderRefundService`](../app/Services/Orders/OrderRefundService.php); duyệt/từ chối/xác nhận chỉ `tenant.role:owner`; dữ liệu `order_refunds`, `payment_events`, `payment_notices`.
  - COD: `POST /api/admin/orders/{id}/cod/collection` (`orders.update_status`) và `/cod/remittance` (`tenant.role:owner,admin`) — [`Merchant/OrderController::recordCodCollection/recordCodRemittance`](../app/Http/Controllers/Api/Merchant/OrderController.php) → [`Orders/CodCollectionService`](../app/Services/Orders/CodCollectionService.php); đối soát đợt `GET/POST /api/admin/cod-settlements` — [`Merchant/CodSettlementController`](../app/Http/Controllers/Api/Merchant/CodSettlementController.php) → [`Orders/CodSettlementService::create`](../app/Services/Orders/CodSettlementService.php); dữ liệu `cod_settlements`, `cod_settlement_items`, cột COD trên `orders`.
- **Test:** [`BankHubCheckoutTest`](../tests/Feature/BankHubCheckoutTest.php) (`test_linked_shop_creates_a_qr_order_and_confirms_a_matching_deposit_once`, `test_unlinked_shop_rejects_banking_and_vnpay_without_consuming_the_cart`, `test_duplicate_replay_and_second_deposit_are_distinguished`, `test_cross_tenant_notification_replay_cannot_pay_the_second_shop`, `test_cancelled_order_does_not_accept_a_late_deposit`, `test_sandbox_simulation_posts_the_persisted_payment_and_only_ipn_marks_it_paid`); [`LegacyVnpayCallbackTest`](../tests/Feature/LegacyVnpayCallbackTest.php); [`PaymentReconciliationContractTest`](../tests/Feature/Contract/PaymentReconciliationContractTest.php); [`PaymentOperationsPermissionTest`](../tests/Feature/Contract/PaymentOperationsPermissionTest.php); [`OrderRefundAndCodSettlementTest`](../tests/Feature/OrderRefundAndCodSettlementTest.php); [`OrderLifecycleAndCodTest`](../tests/Feature/OrderLifecycleAndCodTest.php); [`PaymentPostgresTest`](../tests/Feature/Payments/PaymentPostgresTest.php) (opt-in `PAYMENT_PG_TEST=1`). Test Bank Hub dùng `Http::fake`, không gọi provider thật.

### 3.6 Tồn kho, kho và trả hàng

- **Route & middleware:**
  - `GET /api/admin/inventory/levels` — stack admin + `tenant.permission:inventory.view`; `POST /api/admin/inventory/adjust` — `tenant.permission:inventory.adjust`.
  - `GET/POST/PUT/PATCH/DELETE /api/admin/locations...` — `tenant.permission:locations.view` / `locations.manage`.
  - `GET /api/admin/fulfillments`, `GET /api/admin/fulfillments/{id}` — `tenant.permission:fulfillments.view`; `PUT /api/admin/fulfillments/{id}/status` — `fulfillments.update_status`.
  - `PUT /api/admin/orders/{id}/status` — `tenant.permission:orders.update_status` (controller kiểm thêm `fulfillments.update_status` khi đổi `fulfillment_status`).
  - `GET /api/admin/returns` (`returns.view`), `POST /api/admin/orders/{orderId}/returns` (`returns.process`), `POST /api/admin/returns/{returnId}/restock` (`returns.restock`).
- **Request:** `AdjustInventoryRequest`, `ListInventoryLevelsRequest`, `StoreLocationRequest`, `UpdateLocationRequest`, `UpdateFulfillmentStatusRequest`, `UpdateOrderStatusRequest`, `ProcessReturnRequest` (đều trong `Http/Requests/Tenant/`).
- **Controller:**
  - [`Merchant/InventoryController`](../app/Http/Controllers/Api/Merchant/InventoryController.php) (`levels`, `adjust`).
  - [`Merchant/LocationController`](../app/Http/Controllers/Api/Merchant/LocationController.php) (`index`, `store`, `show`, `update`, `destroy`).
  - [`Merchant/FulfillmentController`](../app/Http/Controllers/Api/Merchant/FulfillmentController.php) (`index`, `show`, `updateStatus`) chỉ cập nhật `fulfillments`; hiệu ứng tồn kho khi giao hàng nằm ở order status (xem dưới).
  - [`Merchant/OrderController::updateStatus`](../app/Http/Controllers/Api/Merchant/OrderController.php) → [`Orders/OrderLifecycleService::assertTransitionSet/apply`](../app/Services/Orders/OrderLifecycleService.php); khi hủy đơn gọi `InventoryService::releaseForOrder` (hoặc `restoreLegacyStock` nếu đơn cũ chưa có reservation); khi `fulfillment_status` chuyển sang `fulfilled` gọi `InventoryService::dispatchForOrder`.
  - [`Merchant/ReturnController`](../app/Http/Controllers/Api/Merchant/ReturnController.php) (`index`, `processReturn`, `restockReturn`) → [`Returns/ReturnService`](../app/Services/Returns/ReturnService.php).
- **Service/quy tắc tồn:**
  - [`Inventory/InventoryService`](../app/Services/Inventory/InventoryService.php): nguồn tồn là `inventory_levels` (`on_hand`, `committed`, `available`) theo `location_id`/`variant_id`; `product_variants.stock_quantity` là mirror được `syncVariantMirror` cập nhật. `availableFor` cộng `available` trên các location active/fulfillment, fallback mirror nếu chưa có level.
  - `adjustInventory`: transaction, `lockedLevel` (`lockForUpdate`), cập nhật `on_hand`/`committed` hoặc `available`, ghi `inventory_movements` khi đổi `on_hand`, đồng bộ mirror.
  - `reserve`: transaction, khóa các level active theo `location_id`, cộng `committed`, tạo `inventory_reservations` (checkout_id = `order_number`), ném `INSUFFICIENT_AVAILABLE` nếu thiếu; `releaseForOrder` trả `committed` về, `dispatchForOrder` trừ `on_hand`/`committed` và ghi movement `order_fulfill`.
  - `ReturnService::processReturn` tạo `order_returns`, đổi đơn sang `returned`/`cancelled` (hoặc restock ngay nếu status `restocked`); `restockReturn` kiểm chưa restock rồi gọi `InventoryService::adjustInventory` tại location mặc định.
- **Dữ liệu:** tenant `locations`, `inventory_levels`, `inventory_reservations`, `inventory_movements`, `stock_transfers`, `stock_transfer_items`, `fulfillments`, `order_returns`, `orders` (trạng thái/giao hàng), `product_variants.stock_quantity`.
- **Test:** [`InventoryTruthTest`](../tests/Feature/InventoryTruthTest.php) (`test_storefront_cart_and_merchant_report_the_same_availability`, `test_checkout_reserves_from_levels_and_keeps_the_mirror_in_sync`, `test_cancel_releases_reserved_units_and_dispatch_consumes_them`, `test_backfill_is_additive_and_never_inflates_existing_levels`); [`InventoryContractTest`](../tests/Feature/Contract/InventoryContractTest.php); [`LocationContractTest`](../tests/Feature/Contract/LocationContractTest.php); [`FulfillmentContractTest`](../tests/Feature/Contract/FulfillmentContractTest.php); [`OrderLifecycleAndCodTest`](../tests/Feature/OrderLifecycleAndCodTest.php) (`test_only_matrix_transitions_are_accepted_and_timestamps_are_stamped`, `test_cancel_after_dispatch_is_refused_so_stock_is_not_inflated`); [`ReturnContractTest`](../tests/Feature/Contract/ReturnContractTest.php) (`test_restocked_return_on_create_restores_inventory_to_default_location`); [`OrderContractTest::test_cancelling_restores_stock_once`](../tests/Feature/Contract/OrderContractTest.php).

### 3.7 Site builder (Puck site pages)

- **Route & middleware (admin):** dưới `/api/admin/site-pages` — stack admin + `tenant.permission:site_pages.manage` ([routes/admin.php](../routes/admin.php)):
  - `GET /api/admin/site-pages`, `GET /{slug}`, `GET /{slug}/versions`, `POST /{slug}/versions/{version}/restore`, `POST /` (tạo trang), `PUT /{slug}/draft`, `POST /{slug}/publish`.
- **Route & middleware (public):** stack storefront ([routes/tenant.php](../routes/tenant.php)):
  - `GET /api/site-pages/{slug}`, `GET /api/product-layout/{identifier}`, `GET /api/storefront-theme`.
- **Request:** [`CreateSitePageRequest`](../app/Http/Requests/Tenant/CreateSitePageRequest.php), [`SaveSitePageDraftRequest`](../app/Http/Requests/Tenant/SaveSitePageDraftRequest.php) (`expected_version`, `title`, `data` giới hạn `content/root/zones`), [`PublishSitePageRequest`](../app/Http/Requests/Tenant/PublishSitePageRequest.php), [`RestoreSitePageVersionRequest`](../app/Http/Requests/Tenant/RestoreSitePageVersionRequest.php).
- **Controller:**
  - [`Merchant/SitePageAdminController`](../app/Http/Controllers/Api/Merchant/SitePageAdminController.php) (`index`, `show`, `store`, `versions`, `restoreVersion`, `updateDraft`, `publish`) gọi `SitePageService`, bắt `SitePageVersionConflict` trả `409` kèm `current_version`, tính `has_unpublished_changes`/`unpublished_changes` bằng `SitePageDiff`.
  - [`Storefront/SitePageController`](../app/Http/Controllers/Api/Storefront/SitePageController.php) (`show`, `productLayout`, `theme`) chỉ đọc dữ liệu publish.
- **Service:**
  - [`SitePage/SitePageService`](../app/Services/SitePage/SitePageService.php): `createPage` (slug theo `page_type`, tạo draft rỗng), `saveDraft` (sanitize → `validatePayload` → transaction khóa trang, kiểm `draft_version === expected_version`, tăng `draft_version`, **không động** `published_*`), `publish` (khóa trang → kiểm expected_version nếu có → sanitize → `validatePayload` + `validatePublishedContrast` → ghi `published_title`/`published_data`/`published_version`/`published_at` → ghi snapshot `site_page_versions` → xóa cache phiên bản publish cũ), `restoreVersion` (chỉ đổi draft), `publishedPage`/`publishedProductLayout`/`publishedStorefrontAppearance` (chỉ đọc bản publish, hydrate media theo `mediaId`, cache theo version), `hydrateMedia`.
  - [`SitePage/SitePageValidator`](../app/Services/SitePage/SitePageValidator.php): kiểm `content`/`root`, kích thước/depth, allowlist `COMPONENT_TYPES`, giới hạn `MAX_BLOCKS`, theme/banner chỉ ở `home`, media thuộc tenant + mime icon/banner, link chỉ `/` hoặc `http(s)://`, component theo gói qua `TemplateService::assertPageComponentsAllowed`, và `validatePublishedContrast` kiểm tương phản khi publish.
  - [`SitePage/SitePageDiff`](../app/Services/SitePage/SitePageDiff.php), [`SitePage/SitePageTheme`](../app/Services/SitePage/SitePageTheme.php), [`SitePage/SitePageMedia`](../app/Services/SitePage/SitePageMedia.php).
- **Dữ liệu:** tenant `site_pages` (draft vs published), `site_page_versions` (snapshot theo `version`), `media` (hydrate theo tenant); cache public key `tenant_<id>_site_page_<slug>_v<version>_payload2`, không cache draft. Seeder `TenantSitePageSeeder` tạo 6 trang mặc định.
- **Test:** [`SitePageApiTest`](../tests/Feature/SitePageApiTest.php) (`test_autosave_increments_draft_version_and_rejects_stale_writes`, `test_only_publish_changes_the_public_payload`, `test_publish_rejects_a_stale_expected_version`, `test_payload_component_media_and_link_rules_are_enforced`, `test_public_title_stays_on_the_published_version_until_a_new_publish`, `test_media_is_resolved_from_the_tenant_media_table`); [`SitePageAccessTest`](../tests/Feature/SitePageAccessTest.php); [`SitePageDiffTest`](../tests/Feature/SitePageDiffTest.php); [`PuckProductionValidationTest`](../tests/Feature/PuckProductionValidationTest.php) (`test_low_contrast_palette_saves_as_draft_but_is_blocked_on_publish`, `test_storefront_theme_returns_only_the_published_partial_palette`, `test_published_banners_are_public_and_draft_stays_private`); [`PuckLayoutsTest`](../tests/Feature/PuckLayoutsTest.php) (`test_publish_stores_version_snapshots_and_versions_lists_them`, `test_restore_version_only_updates_the_draft_and_checks_version_and_existence`, `test_product_layout_resolves_product_then_category_then_shop_and_skips_drafts_and_empty_snapshots`).

## 4. Ba câu hỏi kiểm tra R7

### 4.1 Hạn mức sản phẩm được kiểm tra ở đâu?

Đường đi: [README](../README.md) → mục Sản phẩm ở trên → code + test.

1. Request `POST /api/admin/products` qua middleware `tenant.permission:products.create` vào [`Merchant/ProductController::store`](../app/Http/Controllers/Api/Merchant/ProductController.php).
2. Controller gọi [`ProductService::create`](../app/Services/Catalog/ProductService.php). Hàm tạo slug duy nhất trước, rồi lấy `Tenant` hiện tại và gọi `QuotaService::enforce($tenant, 'products', 1, $create)`.
3. [`QuotaService::enforce`](../app/Services/Platform/QuotaService.php) mở transaction central, khóa dòng `tenants` bằng `lockForUpdate()`, gọi `assertWithin($tenant, 'products', 1)`:
   - `limitsForTenant` lấy `max_products` (hoặc `products`) từ plan của subscription `active`/`trialing` và override `tenant_resource_overrides`;
   - `usage` đếm số `products` trong đúng schema tenant qua `$tenant->run(...)`;
   - vượt hạn mức ném `ValidationException` trên key `products` (HTTP 422), callback không chạy.
4. Nếu còn hạn mức, callback chạy transaction tenant tạo `Product` + biến thể qua [`ProductVariantService`](../app/Services/Catalog/ProductVariantService.php); callback nằm trong lock của bước 3 nên hai request tranh suất cuối không thể cùng qua kiểm tra. (Nhánh không tìm thấy tenant record gọi callback trực tiếp — ghi nhận trong kế hoạch R1.)
5. Test: [`SuperAdminDomainsTemplatesResourcesTest::test_resource_quotas_overrides_feature_flag_priority_and_downgrade_keeps_data`](../tests/Feature/SuperAdminDomainsTemplatesResourcesTest.php) (sản phẩm thứ 2 bị `422` với lỗi key `products`), `test_quotas_are_enforced_on_real_writes_for_staff_media_and_domains`; rollback khi biến thể lỗi ở [`ProductAdminContractTest::test_store_rolls_back_product_and_keeps_storefront_cache_when_variant_fails`](../tests/Feature/Contract/ProductAdminContractTest.php); cấu hình quota ở [`QuotaService`](../app/Services/Platform/QuotaService.php) và `SuperAdmin/PlatformResourceController`.

Giới hạn kiểm chứng: test mặc định chạy SQLite, không chứng minh khóa đồng thời PostgreSQL; kịch bản hai connection PostgreSQL là kiểm tra bổ sung theo kế hoạch.

### 4.2 Điều gì ngăn hai lần đặt hàng trừ tồn hai lần?

Có nhiều lớp bảo vệ, không chỉ một middleware:

1. **Lớp chống lặp theo yêu cầu:** [`Storefront/CheckoutController::placeOrder`](../app/Http/Controllers/Api/Storefront/CheckoutController.php) đọc header `Idempotency-Key`, tạo `scope_hash` (tenant + actor + session + key) và `request_hash` (thông tin người mua/địa chỉ/phương thức/gói) qua [`CheckoutSubmissionService::scopeHash/requestHash`](../app/Services/Checkout/CheckoutSubmissionService.php), rồi `begin` trong bảng tenant `checkout_submissions` có unique trên `scope_hash`:
   - key đã có với payload khác → `409 idempotency_key_conflict`;
   - đang `processing` chưa có đơn → `409 submission_in_progress`;
   - đã có `order_id` → replay trả đúng đơn cũ `201`, `notify=false`, không ghi đơn/tồn/mail lần hai;
   - key thiếu (hoặc lỗi tạo hash) fallback nhánh `placeWithoutSubmission` để giữ tương thích cũ; nhánh chuẩn vẫn dùng key.
   - Lưu ý: alias `idempotency` của [`IdempotencyMiddleware`](../app/Http/Middleware/IdempotencyMiddleware.php) được đăng ký ở [`bootstrap/app.php`](../bootstrap/app.php) nhưng hiện **không gắn** vào route `POST /api/checkout`; chống lặp checkout nằm ở `CheckoutSubmissionService` + DB.
2. **Lớp khóa tồn kho:** [`OrderPlacementService::place`](../app/Services/Checkout/OrderPlacementService.php) mở **một** `DB::transaction`: khóa `Cart` `lockForUpdate`, tính lại quote (`QuoteService`), từ chối quote stale (`409 quote_stale`) hoặc quote hết hạn (`409 quote_expired`), rồi với từng dòng gọi [`InventoryService::reserve`](../app/Services/Inventory/InventoryService.php). `reserve` mở transaction, khóa các dòng `inventory_levels` active theo `location_id` bằng `lockForUpdate`, kiểm tổng `available`, tăng `committed` theo location, ghi `inventory_reservations` (status `reserved`, `checkout_id = order_number`). Thiếu hàng ném `INSUFFICIENT_AVAILABLE` làm rollback cả transaction (không có đơn, không trừ tồn, giỏ giữ nguyên).
3. **Lớp trạng thái đơn/tồn:** đơn mới ghi trong cùng transaction với:
   - `Order`/`OrderItem` + snapshot giá;
   - `DiscountRedemption` (nếu có coupon);
   - `orders.checkout_quote_id`, quote chuyển `confirmed`;
   - `BankHubPayment` (nếu `banking`) — token/QR chỉ hoàn tất qua IPN;
   - xóa `cart_items`/`cart`, cập nhật submission `completed`.
   Khi hủy/giao, [`Merchant/OrderController::updateStatus`](../app/Http/Controllers/Api/Merchant/OrderController.php) gọi `InventoryService::releaseForOrder` hoặc `dispatchForOrder`, chỉ xử lý reservation `status=reserved` khớp `order_number` (có `assertReservationMatchesOrder`); `OrderLifecycleService` chặn hủy sau khi đã dispatch/đã thu tiền.
4. **Test:** [`CheckoutCartFlowTest::test_duplicate_checkout_with_same_idempotency_key_creates_one_order_and_deducts_stock_once`](../tests/Feature/CheckoutCartFlowTest.php), `test_distinct_guest_sessions_with_same_idempotency_key_receive_their_own_orders`, `test_insufficient_stock_checkout_leaves_no_order_or_stock_deduction`; [`CheckoutQuoteStaleTest`](../tests/Feature/Contract/CheckoutQuoteStaleTest.php) (`test_repriced_confirmation_requires_a_new_key_and_never_rebinds_a_placed_order`); [`InventoryTruthTest::test_checkout_reserves_from_levels_and_keeps_the_mirror_in_sync`](../tests/Feature/InventoryTruthTest.php), `test_cancel_releases_reserved_units_and_dispatch_consumes_them`; [`OrderContractTest::test_cancelling_restores_stock_once`](../tests/Feature/Contract/OrderContractTest.php); [`OrderLifecycleAndCodTest::test_cancel_after_dispatch_is_refused_so_stock_is_not_inflated`](../tests/Feature/OrderLifecycleAndCodTest.php).

Giới hạn: SQLite test không chứng minh tranh chấp khóa hai connection; cần PostgreSQL cô lập (xem kế hoạch R1/R8) cho ca hai checkout đồng thời còn một suất.

### 4.3 Vì sao bản nháp chưa hiển thị trên storefront?

1. **Hai tập cột tách biệt:** bảng `site_pages` có `draft_data`/`draft_version`/`title` và `published_data`/`published_version`/`published_title`/`published_at` ([migration tenant](../database/migrations/tenant/2026_01_01_000001_create_tenant_schema.php)).
2. **Admin chỉ ghi draft:** [`Merchant/SitePageAdminController::updateDraft`](../app/Http/Controllers/Api/Merchant/SitePageAdminController.php) gọi [`SitePageService::saveDraft`](../app/Services/SitePage/SitePageService.php): sanitize → validate → transaction khóa trang → kiểm `draft_version` → ghi `draft_data`, tăng `draft_version`, có thể đổi `title`; **không** đụng `published_*` và không xóa cache public.
3. **Chỉ `publish` mới công khai:** `SitePageService::publish` khóa trang, kiểm `expected_version` nếu có, sanitize + `validatePayload` + `validatePublishedContrast`, ghi `published_title`/`published_data`/`published_version`/`published_at`, ghi snapshot `site_page_versions`, và xóa cache của phiên bản publish cũ. `restoreVersion` chỉ đưa snapshot về draft, không publish.
4. **Storefront chỉ đọc published:** [`Storefront/SitePageController::show`](../app/Http/Controllers/Api/Storefront/SitePageController.php) gọi `SitePageService::publishedPage($slug)`. Hàm này trả `null` nếu `published_data` không phải mảng (trang mới tạo chưa publish → controller trả `404` "Trang chưa được xuất bản."); nếu đã publish thì dùng `published_data` + `published_title` (không dùng `title`/`draft_data`), hydrate media từ bảng `media` của tenant, cache theo `published_version` (`tenant_<id>_site_page_<slug>_v<version>_payload2`). Tương tự, `publishedProductLayout` bỏ qua trang không có `published_data`/không có block; `publishedStorefrontAppearance` chỉ đọc `published_data` của `home`. Middleware tenant ([routes/tenant.php](../routes/tenant.php)) tách shop và chặn truy cập chéo.
5. **Test:** [`SitePageApiTest::test_only_publish_changes_the_public_payload`](../tests/Feature/SitePageApiTest.php), `test_autosave_increments_draft_version_and_rejects_stale_writes`, `test_publish_rejects_a_stale_expected_version`, `test_public_title_stays_on_the_published_version_until_a_new_publish`; [`PuckProductionValidationTest::test_published_banners_are_public_and_draft_stays_private`](../tests/Feature/PuckProductionValidationTest.php), `test_low_contrast_palette_saves_as_draft_but_is_blocked_on_publish`; [`PuckLayoutsTest::test_product_layout_resolves_product_then_category_then_shop_and_skips_drafts_and_empty_snapshots`](../tests/Feature/PuckLayoutsTest.php); [`SitePageAccessTest`](../tests/Feature/SitePageAccessTest.php) (`test_unauthenticated_requests_are_rejected_but_public_pages_are_open`).
