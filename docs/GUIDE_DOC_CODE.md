# Hướng dẫn đọc hiểu mã nguồn (MVC phân tán + multi-tenant schema-per-tenant)

Tài liệu tự chứa cho repo `backend/`, dành cho người mới đọc luồng request từ View (Next.js) qua route, middleware, controller, service tới Model/DB và test. Đường dẫn đã đối chiếu với cây mã sau R1–R5 (ngày 2026-12-19).

Tài liệu liên quan:

- [README](../README.md) — điểm bắt đầu ngắn gọn và 3 câu hỏi R7.
- [READING_FLOWS.md](READING_FLOWS.md) — sơ đồ kiến trúc, bản đồ 36 controller / 4 request / service và hướng dẫn chi tiết 7 luồng: tạo shop, phân quyền, sản phẩm, checkout, thanh toán, tồn kho, site builder.
- [database_schema.md](database_schema.md) — schema `public` và `tenant{id}` thực tế từ migration.
- [MODEL_SCHEMA_MAP.md](MODEL_SCHEMA_MAP.md) — bản đồ Model → bảng → connection/ngữ cảnh tenant (bổ sung ở R6).
- [refactor-conventions.md](refactor-conventions.md) — envelope `{data, meta}` và các payload phẳng.
- [BACKEND_REFACTOR_MAP.md](BACKEND_REFACTOR_MAP.md) — bảng đối chiếu lịch sử tại `42c45cd` (tên cũ → mới, dùng để tra cứu, không phải đường dẫn hiện tại).
- [../ROADMAP.md](../ROADMAP.md) — trạng thái và hạng mục còn mở.

---

## 1. Mô hình tổng thể

Laravel là **Model + Controller**, trả JSON REST cho hai View Next.js (storefront/merchant admin và cổng Super Admin). Backend chỉ cung cấp API; không còn Filament hay route web PDF hóa đơn.

```text
                       [ VIEW ]
   Next.js storefront + merchant admin        Next.js Super Admin portal
   (frontend/src/app/(storefront), (app))     (platform host, gọi /api/superadmin/*)
                       │ REST JSON                          │ REST JSON
                       ▼                                    ▼
                    [ CONTROLLER + MIDDLEWARE ]  (backend/routes, app/Http)
   routes/tenant.php  → storefront/customer theo domain (api, UseRequestedTenantHost,
                        InitializeTenancyByDomain, PreventAccessFromCentralDomains)
   routes/api.php     → central auth/subscription + /api/admin + /api/superadmin + webhook
   routes/admin.php   → merchant admin (nạp trong api.php dưới prefix /api/admin)
   Middleware chính: host.scope, auth:sanctum, token.actor, InitializeTenancyForAdmin,
                     tenant.role, tenant.permission, tenant.open, customer.auth
                       ▼
                    [ SERVICE + MODEL / DB ]
   Services: Catalog, SitePage, Checkout, Payment, Inventory, Returns, Orders,
             Invoices, Platform, Search, Subscription, Tenant, Customer
   Central (public): Tenant, Domain, User, UserTenant, Plan, Subscription,
                     StaffInvitation, BankHubConnection, PaymentNotification,
                     CustomerAccount, PlatformInvoice...
   Tenant (tenant_*): Category, Product, ProductVariant, Cart, Order, SitePage,
                     BankHubPayment, Inventory*, Webhook...
```

Các tầng host được tách bằng middleware `host.scope` (`EnsureHostScope`):

- **root** (`localhost` / `<root-domain>`): auth merchant, tạo cửa hàng, `/api/admin` merchant.
- **platform** (`platform.<root-domain>`): Super Admin API `/api/superadmin/*`.
- **tenant** (`<shop>.<root-domain>`): storefront và customer.
- **api** (tuỳ chọn, `TENANCY_API_DOMAIN`): host API riêng (ví dụ `api.<root-domain>`) được chấp nhận cho cả `admin`, `auth`, `platform`; khi rỗng thì giữ hành vi như ba host trên. Storefront vẫn resolve tenant qua `X-Tenant-Host`.

Sơ đồ đầy đủ hơn ở [READING_FLOWS.md §1](READING_FLOWS.md).

---

## 2. Lộ trình đọc theo luồng request

### Bước 1 — Khởi động multi-tenancy

1. [`config/tenancy.php`](../config/tenancy.php): driver database, middleware pipeline, `root_domain`, `platform_domain`, `central_domains`.
2. [`app/Providers/TenancyServiceProvider.php`](../app/Providers/TenancyServiceProvider.php): event hooks tạo/migrate/seed schema khi tạo tenant; đăng ký [routes/tenant.php](../routes/tenant.php).
3. [`app/Models/Tenant.php`](../app/Models/Tenant.php): đại diện mỗi cửa hàng.

### Bước 2 — Định tuyến

1. [routes/tenant.php](../routes/tenant.php): storefront/customer. Middleware theo thứ tự: `api`, `UseRequestedTenantHost`, `InitializeTenancyByDomain`, `PreventAccessFromCentralDomains`, `platform.maintenance:storefront`. `UseRequestedTenantHost` cho phép storefront gửi header `X-Tenant-Host` khi API base vẫn là env. Controller nằm ở nhóm `Api/Storefront/*` (trừ controller dùng chung còn giữ ở `Api/Tenant/*`: `InvoiceController`, `PaymentNoticeController`, `TenantCategoryController`).
2. [routes/api.php](../routes/api.php): central (`/api/auth/*`, `/api/subscription/*`), merchant admin (`/api/admin/*` nạp từ [routes/admin.php](../routes/admin.php) qua `InitializeTenancyForAdmin`), Super Admin (`/api/superadmin/*`, host `platform`), webhook `POST /api/webhooks/sepay-bank-hub` (IPN Bank Hub) và `POST /api/webhooks/sepay-saas`.
3. [routes/web.php](../routes/web.php): trang Blade tối thiểu (`/`). Cổng quản trị nền tảng là Next.js Super Admin portal gọi `/api/superadmin/*`; PDF hóa đơn tải qua `GET /api/superadmin/invoices/{id}/pdf`.

### Bước 3 — Middleware và phân quyền

- [`EnsureHostScope`](../app/Http/Middleware/EnsureHostScope.php) (`host.scope:admin|platform|auth`): sai host trả `404`.
- [`InitializeTenancyForAdmin`](../app/Http/Middleware/InitializeTenancyForAdmin.php): resolve tenant từ `X-Tenant-Id` hoặc membership đầu tiên, khởi tạo/đóng tenancy quanh request (`finally`); chạy **trước** route model binding theo [`bootstrap/app.php`](../bootstrap/app.php).
- [`CheckTenantRole`](../app/Http/Middleware/CheckTenantRole.php) (`tenant.role`) và [`CheckTenantPermission`](../app/Http/Middleware/CheckTenantPermission.php) (`tenant.permission`): dùng lại membership đã resolve, kiểm quyền hiệu lực.
- [`RestrictTokenActor`](../app/Http/Middleware/RestrictTokenActor.php) (`token.actor:merchant|customer`) và [`AuthenticateCustomer`](../app/Http/Middleware/AuthenticateCustomer.php) (`customer.auth`): tách actor merchant/customer.
- `IdempotencyMiddleware` (`idempotency`) được đăng ký alias ở [`bootstrap/app.php`](../bootstrap/app.php), nhưng chống gửi lặp checkout hiện được thực hiện ở [`CheckoutSubmissionService`](../app/Services/Checkout/CheckoutSubmissionService.php) (unique `checkout_submissions.scope_hash`) chứ không gắn vào route checkout.
- Quyền theo role ở [`config/tenant_permissions.php`](../config/tenant_permissions.php): `owner`/`admin` = `*`; `staff` allowlist và `staff_groups` cho lời mời nhân viên. [`UserTenant::effectivePermissions`](../app/Models/UserTenant.php) là nguồn duy nhất cho quyền hiệu lực.
- `EnsureTenantNotSuspended` (`tenant.writable`), `EnsureTenantOpenForSales` (`tenant.open`), `EnforceSupportAccess`, `EnsureMaintenanceMode` (`platform.maintenance`) bổ sung ranh giới vận hành.

### Bước 4 — Controller, Request và Service sau R1–R5

- **Controller** tổ chức theo người gọi:
  - `app/Http/Controllers/Api/SuperAdmin/*` — nền tảng.
  - `app/Http/Controllers/Api/Merchant/*` — owner/staff trong shop (`/api/admin`), ví dụ [`Merchant/ProductController`](../app/Http/Controllers/Api/Merchant/ProductController.php), [`Merchant/SitePageAdminController`](../app/Http/Controllers/Api/Merchant/SitePageAdminController.php), [`Merchant/InventoryController`](../app/Http/Controllers/Api/Merchant/InventoryController.php), [`Merchant/BankHubConnectionController`](../app/Http/Controllers/Api/Merchant/BankHubConnectionController.php).
  - `app/Http/Controllers/Api/Storefront/*` — khách/customer trên tenant host, ví dụ [`Storefront/ProductController`](../app/Http/Controllers/Api/Storefront/ProductController.php), [`Storefront/CheckoutController`](../app/Http/Controllers/Api/Storefront/CheckoutController.php), [`Storefront/BankHubCheckoutController`](../app/Http/Controllers/Api/Storefront/BankHubCheckoutController.php), [`Storefront/SitePageController`](../app/Http/Controllers/Api/Storefront/SitePageController.php).
  - `app/Http/Controllers/Api/Tenant/*` — chỉ còn 4 class dùng chung/giữ lại: `InvoiceController`, `PaymentNoticeController`, `TenantCategoryController`, `TenantAdminController`.
  - `app/Http/Controllers/Api/*.php` — controller trung tâm: `AuthController`, `BankHubIpnController`, `VNPayCallbackController`, `MerchantStoreController`, `MerchantSubscriptionInvoiceController`, `SaasWebhookController`, `StaffInvitationAcceptanceController`, `SubscriptionController`, `AppInstallController`.
- **Request** giữ vị trí chung `Http/Requests/Api` và `Http/Requests/SuperAdmin`; 4 request riêng cho catalog đã sang `Http/Requests/Merchant` (`StoreProductRequest`, `StoreProductVariantRequest`, `UpdateProductRequest`, `UpdateProductVariantRequest`); phần lớn request còn lại vẫn ở `Http/Requests/Tenant`.
- **Service** nhóm theo nghiệp vụ: `Catalog/` (`ProductService`, `ProductVariantService`), `SitePage/` (`SitePageService`, `SitePageValidator`, `SitePageDiff`, `SitePageTheme`, `SitePageMedia`), `Checkout/`, `Payment/` (`BankHubService`, `VNPayService`, `BankHubIpnSettlementService`, `VNPaySettlementService`), `Inventory/`, `Returns/`, `Orders/`, `Invoices/`, `Platform/`, `Search/`, `Subscription/`, `Tenant/`, `Customer/`.
- Bảng đổi tên đầy đủ 36 controller, 4 request và 8 service: [READING_FLOWS.md §2](READING_FLOWS.md).

### Bước 5 — Model và DB (central vs tenant)

1. Central (`database/migrations/`): `Tenant`, `Domain`, `User`, `UserTenant`, `Plan`, `Subscription`, `StaffInvitation`, `BankHubConnection`, `CustomerAccount`, `PaymentNotification`, `PlatformInvoice`, `App`/`AppInstallation`, `AuditLog`, `PlatformSetting`, ...
2. Tenant (`database/migrations/tenant/`): `Category`, `Product`, `ProductVariant`, `Attribute`, `AttributeValue`, `VariantAttributeValue`, `Media`, `ProductImage`, `Customer`, `Cart`, `CartItem`, `Order`, `OrderItem`, `CheckoutQuote`, `CheckoutSubmission`, `Location`, `InventoryLevel`, `InventoryMovement`, `InventoryReservation`, `StockTransfer`, `Fulfillment`, `OrderReturn`, `Discount`, `CustomerSegment`, `Review`, `ReviewImage`, `SitePage`, `SitePageVersion`, `BankHubPayment`, `Webhook`, ...
3. Bảng nào thuộc central phải `getConnectionName()`/trait về central; model tenant để mặc định để đọc trên connection tenant. Bản đồ đầy đủ 85 Model, cột và connection: [MODEL_SCHEMA_MAP.md](MODEL_SCHEMA_MAP.md). Chi tiết bảng/cột: [database_schema.md](database_schema.md).

### Bước 6 — View (Next.js)

1. Storefront và merchant admin: `frontend/src/app/(storefront)/[store]/…` và `frontend/src/app/(app)/…` (admin, auth, superadmin), gọi API qua `frontend/src/lib/`. `frontend/src/middleware.ts` rewrite host tenant.
2. Cổng nền tảng: Next.js Super Admin portal trên platform host, gọi `/api/superadmin/*`. Backend không còn view quản trị server-rendered.

---

## 3. Câu hỏi trọng tâm khi phản biện

| Câu hỏi | Điểm mấu chốt | File dẫn chứng |
|---|---|---|
| **1. Kiến trúc gì?** | MVC phân tán: Model + Controller + Service ở Laravel; View là Next.js (storefront/merchant và cổng Super Admin). | [routes/tenant.php](../routes/tenant.php), [routes/api.php](../routes/api.php), [routes/admin.php](../routes/admin.php), [`Api/SuperAdmin`](../app/Http/Controllers/Api/SuperAdmin) |
| **2. View khách/chủ shop hoạt động thế nào?** | Next.js App Router; middleware rewrite host tenant; gọi REST API kèm header `Host`/`X-Tenant-Host`. | `frontend/src/middleware.ts`, [routes/tenant.php](../routes/tenant.php), [`UseRequestedTenantHost`](../app/Http/Middleware/UseRequestedTenantHost.php) |
| **3. View Super Admin ở đâu?** | Next.js Super Admin portal trên platform host gọi `/api/superadmin/*`; quyền kiểm bằng `platform.permission:*`, audit append-only. | [routes/api.php](../routes/api.php), [`Api/SuperAdmin`](../app/Http/Controllers/Api/SuperAdmin) |
| **4. Đa ngành hàng dùng mô hình gì?** | EAV cho biến thể: `attributes`/`attribute_values`/`variant_attribute_values` + `product_variants`; thông số động lưu `products.specs` (json). | [migration tenant](../database/migrations/tenant/2026_01_01_000001_create_tenant_schema.php), [database_schema.md](database_schema.md) |
| **5. Cô lập dữ liệu tenant ra sao?** | Schema-per-tenant; middleware chuyển `search_path` sang schema từng tenant; bảng tenant-local không có `tenant_id`/FK central. Bằng chứng runtime: SQLite tách file và các bộ PostgreSQL opt-in ghi ở [MODEL_SCHEMA_MAP.md §5](MODEL_SCHEMA_MAP.md). | [`InitializeTenancyForAdmin`](../app/Http/Middleware/InitializeTenancyForAdmin.php), [`TenantDatabaseIsolationTest`](../tests/Feature/TenantDatabaseIsolationTest.php) |
| **6. Phân quyền và actor?** | Role tenant (`owner/admin/staff`) + `UserTenant::effectivePermissions` + `token.actor` tách merchant/customer + `tenant.permission`. | [config/tenant_permissions.php](../config/tenant_permissions.php), [`CheckTenantPermission`](../app/Http/Middleware/CheckTenantPermission.php), [`CheckTenantRole`](../app/Http/Middleware/CheckTenantRole.php), [`RestrictTokenActor`](../app/Http/Middleware/RestrictTokenActor.php) |
| **7. Puck lưu và xuất bản thế nào?** | `site_pages` tách `draft_data`/`published_data` + `site_page_versions`; autosave `expected_version` → 409; public chỉ đọc published, media hydrate theo `mediaId`. | [`Services/SitePage/SitePageService`](../app/Services/SitePage/SitePageService.php), [`Merchant/SitePageAdminController`](../app/Http/Controllers/Api/Merchant/SitePageAdminController.php), [`Storefront/SitePageController`](../app/Http/Controllers/Api/Storefront/SitePageController.php) |
| **8. Thanh toán sandbox?** | Snapshot nhận tiền cùng đơn (`bank_hub_payments`); IPN xác thực rồi đối chiếu tài khoản/mã/số tiền trước khi `paid`; `simulate` chỉ đổi trạng thái mô phỏng. | [`BankHubIpnController`](../app/Http/Controllers/Api/BankHubIpnController.php), [`Services/Payment/BankHubService`](../app/Services/Payment/BankHubService.php), [`Services/Payment/BankHubIpnSettlementService`](../app/Services/Payment/BankHubIpnSettlementService.php), [`Storefront/BankHubCheckoutController`](../app/Http/Controllers/Api/Storefront/BankHubCheckoutController.php) |
| **9. Ba câu hỏi R7?** | Hạn mức sản phẩm, chống trừ tồn hai lần, vì sao bản nháp chưa hiện trên storefront. | [READING_FLOWS.md §4](READING_FLOWS.md): [`ProductService`](../app/Services/Catalog/ProductService.php), [`QuotaService::enforce`](../app/Services/Platform/QuotaService.php), [`OrderPlacementService`](../app/Services/Checkout/OrderPlacementService.php), [`CheckoutSubmissionService`](../app/Services/Checkout/CheckoutSubmissionService.php), [`SitePageService`](../app/Services/SitePage/SitePageService.php) |

---

## 4. Test đọc kèm (tên file hiện có)

- Định tuyến/tenant: [HostSeparationTest](../tests/Feature/HostSeparationTest.php), [TenantAccessFlowTest](../tests/Feature/TenantAccessFlowTest.php), [TenantDatabaseIsolationTest](../tests/Feature/TenantDatabaseIsolationTest.php).
- Catalog: [CatalogApiTest](../tests/Feature/CatalogApiTest.php), [ProductAdminContractTest](../tests/Feature/Contract/ProductAdminContractTest.php).
- Giỏ và checkout: [CheckoutCartFlowTest](../tests/Feature/CheckoutCartFlowTest.php), [CartContractTest](../tests/Feature/Contract/CartContractTest.php), [OrderContractTest](../tests/Feature/Contract/OrderContractTest.php), [CheckoutQuoteStaleTest](../tests/Feature/Contract/CheckoutQuoteStaleTest.php).
- Puck/site builder: [SitePageApiTest](../tests/Feature/SitePageApiTest.php), [SitePageAccessTest](../tests/Feature/SitePageAccessTest.php), [SitePageDiffTest](../tests/Feature/SitePageDiffTest.php), [PuckProductionValidationTest](../tests/Feature/PuckProductionValidationTest.php), [PuckLayoutsTest](../tests/Feature/PuckLayoutsTest.php).
- Nhân viên/thư mời: [StaffInvitationFlowTest](../tests/Feature/StaffInvitationFlowTest.php), [StaffContractTest](../tests/Feature/Contract/StaffContractTest.php), [AdminAccessContractTest](../tests/Feature/Contract/AdminAccessContractTest.php).
- Tồn kho/đơn/trả hàng: [InventoryTruthTest](../tests/Feature/InventoryTruthTest.php), [InventoryContractTest](../tests/Feature/Contract/InventoryContractTest.php), [OrderLifecycleAndCodTest](../tests/Feature/OrderLifecycleAndCodTest.php), [ReturnContractTest](../tests/Feature/Contract/ReturnContractTest.php).
- Bank Hub/thanh toán: [BankHubCheckoutTest](../tests/Feature/BankHubCheckoutTest.php), [PaymentExpiryAndResumeTest](../tests/Feature/PaymentExpiryAndResumeTest.php), [LegacyVnpayCallbackTest](../tests/Feature/LegacyVnpayCallbackTest.php), [PaymentReconciliationContractTest](../tests/Feature/Contract/PaymentReconciliationContractTest.php), [PaymentOperationsPermissionTest](../tests/Feature/Contract/PaymentOperationsPermissionTest.php).
- Super Admin: [SuperAdminAccessTest](../tests/Feature/SuperAdminAccessTest.php), [SuperAdminContractTest](../tests/Feature/Contract/SuperAdminContractTest.php).
- Hợp đồng theo module: `tests/Feature/Contract/*ContractTest.php`.

Test backend mặc định dùng SQLite. Riêng `TenantDatabaseIsolationTest` dùng các file SQLite tách biệt để chứng minh ranh giới hành vi — **không** chứng minh PostgreSQL `search_path`; các phép kiểm PostgreSQL thật là opt-in (`SuperAdminPostgresIsolationTest`, `PaymentPostgresTest`, `PostgresVectorTest`, xem [MODEL_SCHEMA_MAP.md §5](MODEL_SCHEMA_MAP.md)).

---

## 5. Lệnh kiểm chứng

Tại `backend/`:

```bash
composer test          # hoặc: php artisan test
composer lint          # Pint theo phạm vi trong composer.json
php artisan test --filter=SitePage
```

Đọc thêm [`../ROADMAP.md`](../ROADMAP.md) để biết phép kiểm nào đã đạt và hạng mục nào còn mở (PostgreSQL hai chiều, checkout đồng thời, coverage, p95).
