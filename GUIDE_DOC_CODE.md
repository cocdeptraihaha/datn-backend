# Hướng dẫn đọc hiểu mã nguồn (MVC phân tán + multi-tenant schema-per-tenant)

Tài liệu tự chứa cho repo `backend/`. Giúp người đọc lần theo luồng request từ View (Next.js) qua Controller tới Model/DB và hiểu ranh giới tenant, phục vụ bảo vệ đồ án. Các đường dẫn dưới đây đã đối chiếu checkout ngày 2026-11-28.

Tài liệu liên quan: `backend/ROADMAP.md` (trạng thái và hạng mục còn mở), `backend/docs/database_schema.md` (schema thực tế), `backend/docs/refactor-conventions.md` (envelope `{data, meta}`).

---

## 1. Mô hình tổng thể

Laravel là **Model + Controller**, trả JSON REST cho hai View Next.js (storefront/merchant admin và cổng superadmin). Cổng quản trị nền tảng dùng API `/api/superadmin/*`; Filament đã được gỡ bỏ.

```
                       [ VIEW ]
   Next.js storefront + merchant admin        Next.js Super Admin portal
   (frontend/src/app/(storefront), (app))     (platform host, gọi /api/superadmin/*)
                       │ REST JSON                          │ REST JSON
                       ▼                                    ▼
                    [ CONTROLLER + MIDDLEWARE ]  (backend/routes, app/Http)
   routes/tenant.php  → storefront/customer theo domain
   routes/api.php     → central (auth, subscription) + merchant admin + superadmin + webhook
   routes/admin.php   → merchant admin (nạp trong api.php dưới nhóm admin)
   Middleware: host.scope, auth:sanctum, token.actor, InitializeTenancy*,
               tenant.role, tenant.permission, idempotency, customer.auth
                       ▼
                    [ MODEL / DB ]
   Central (public): Tenant, Domain, User, UserTenant, Plan, Subscription,
                     StaffInvitation, BankHubConnection, CustomerAccount, Invoice...
   Tenant (tenant_*): Category, Product, ProductVariant, Cart, Order, SitePage,
                     BankHubPayment, Inventory*, ...
```

Ba tầng host được tách bằng middleware `host.scope` (`EnsureHostScope`):

- **root** (`localhost` / `<root-domain>`): auth merchant, tạo cửa hàng, `/admin` merchant.
- **platform** (`platform.<root-domain>`): superadmin API `/api/superadmin/*`.
- **tenant** (`<shop>.<root-domain>`): storefront và customer.
- **api** (tuỳ chọn, `TENANCY_API_DOMAIN`): host API riêng (ví dụ `api.<root-domain>`) được chấp nhận cho cả `admin`, `auth`, `platform`; khi rỗng thì hành vi giữ nguyên như ba host trên. Storefront vẫn resolve tenant qua `X-Tenant-Host`.

---

## 2. Lộ trình đọc theo luồng request

### Bước 1 — Khởi động multi-tenancy

1. `config/tenancy.php`: driver database, middleware pipeline, `root_domain`, `platform_domain`, `central_domains`.
2. `app/Providers/TenancyServiceProvider.php`: event hooks tạo/migrate/seed schema khi tạo tenant; đăng ký route tenant.
3. `app/Models/Tenant.php`: đại diện mỗi cửa hàng.

### Bước 2 — Định tuyến

1. `routes/tenant.php`: storefront/customer. Middleware theo thứ tự: `api`, `UseRequestedTenantHost`, `InitializeTenancyByDomain`, `PreventAccessFromCentralDomains`. `UseRequestedTenantHost` cho phép storefront gửi header `X-Tenant-Host` khi API base vẫn là env.
2. `routes/api.php`: central (`/api/auth/*`, `/api/subscription/*`), merchant admin (`/api/admin/*` nạp từ `routes/admin.php` qua `InitializeTenancyForAdmin`), superadmin (`/api/superadmin/*`, host `platform`), webhook `POST /api/webhooks/sepay-bank-hub`.
3. `routes/web.php`: trang Blade tối thiểu (`/`). Cổng quản trị nền tảng là Next.js Super Admin portal gọi `/api/superadmin/*`; backend chỉ cung cấp API và không còn panel Filament hay route web PDF hóa đơn.

### Bước 3 — Middleware và phân quyền

- `EnsureHostScope` (`host.scope:admin|platform|auth`): sai host trả 404.
- `InitializeTenancyForAdmin`: resolve tenant từ `X-Tenant-Id` hoặc membership, khởi tạo/đóng tenancy quanh request; chạy **trước** route model binding (đã chỉnh thứ tự trong `bootstrap/app.php`).
- `CheckTenantRole` (`tenant.role`) và `CheckTenantPermission` (`tenant.permission`): dùng lại membership đã resolve.
- `RestrictTokenActor` (`token.actor:merchant|customer`) và `AuthenticateCustomer` (`customer.auth`): tách actor merchant/customer.
- `IdempotencyMiddleware`: chống gửi lặp checkout.
- Quyền theo role nằm ở `config/tenant_permissions.php` (`owner`/`admin` = `*`; `staff` allowlist; `staff_groups` cho lời mời nhân viên).

### Bước 4 — Model và DB (central vs tenant)

1. Central (`database/migrations/`): `Tenant`, `Domain`, `User`, `UserTenant`, `Plan`, `Subscription`, `StaffInvitation`, `BankHubConnection`, `CustomerAccount`, `Invoice`, `PlatformInvoice`, `App`/`AppInstallation`.
2. Tenant (`database/migrations/tenant/`): `Category`, `Product`, `ProductVariant`, `Attribute`, `AttributeValue`, `VariantAttributeValue`, `Media`, `ProductImage`, `Customer`, `Cart`, `CartItem`, `Order`, `OrderItem`, `Location`, `InventoryLevel`, `InventoryMovement`, `InventoryReservation`, `StockTransfer`, `Fulfillment`, `OrderReturn`, `Discount`, `CustomerSegment`, `Review`, `ReviewImage`, `SitePage`, `BankHubPayment`, `Webhook`.
3. Bảng nào thuộc central phải `getConnectionName()` về central; model tenant để mặc định để đọc trên connection tenant. Chi tiết cột/xem `backend/docs/database_schema.md`.

### Bước 5 — View (Next.js)

1. Storefront và merchant admin: `frontend/src/app/(storefront)/[store]/…` và `frontend/src/app/(app)/…` (admin, auth, superadmin), gọi API qua `frontend/src/lib/`. `frontend/src/middleware.ts` rewrite host tenant.
2. Cổng nền tảng: Next.js Super Admin portal trên platform host, gọi `/api/superadmin/*`. Backend không còn view quản trị server-rendered; PDF hóa đơn tải qua `GET /api/superadmin/invoices/{id}/pdf`.

---

## 3. Câu hỏi trọng tâm khi phản biện

| Câu hỏi | Điểm mấu chốt | File dẫn chứng |
|---|---|---|
| **1. Kiến trúc gì?** | MVC phân tán: Model + Controller ở Laravel; View là Next.js (storefront/merchant và cổng superadmin). | `backend/routes/{tenant,api,admin}.php`, `backend/app/Http/Controllers/Api/SuperAdmin/**` |
| **2. View khách/chủ shop hoạt động thế nào?** | Next.js App Router; middleware rewrite host tenant; gọi REST API kèm header `Host`/`X-Tenant-Host`. | `frontend/src/middleware.ts`, `backend/routes/tenant.php`, `backend/app/Http/Middleware/UseRequestedTenantHost.php` |
| **3. View Super Admin ở đâu?** | Next.js Super Admin portal trên platform host gọi API `/api/superadmin/*`; quyền kiểm bằng `platform.permission:*`, audit append-only. | `backend/routes/api.php`, `backend/app/Http/Controllers/Api/SuperAdmin/**` |
| **4. Đa ngành hàng dùng mô hình gì?** | EAV cho biến thể: `attributes`/`attribute_values`/`variant_attribute_values` + `product_variants`; thông số động lưu `products.specs` (json). Không cần thêm cột khi thêm ngành. | `backend/database/migrations/tenant/2026_01_01_000001_create_tenant_schema.php` |
| **5. Cô lập dữ liệu tenant ra sao?** | Schema-per-tenant; middleware chuyển `search_path` sang schema từng tenant; mọi bảng tenant-local không có `tenant_id`/FK central. Bằng chứng runtime ở ROADMAP (SQLite tách file; PostgreSQL schema còn mở). | `backend/app/Http/Middleware/InitializeTenancyForAdmin.php`, `backend/tests/Feature/TenantDatabaseIsolationTest.php` |
| **6. Phân quyền và actor?** | Role tenant (`owner/admin/staff`) + `token.actor` tách merchant/customer + `tenant.permission`. | `backend/config/tenant_permissions.php`, `backend/app/Http/Middleware/{CheckTenantPermission,CheckTenantRole,RestrictTokenActor}.php` |
| **7. Puck lưu và xuất bản thế nào?** | `site_pages` tách `draft_data`/`published_data`; autosave `expected_version` → 409; public chỉ đọc published, media hydrate theo `mediaId`. | `backend/app/Services/Tenant/SitePageService.php`, `backend/app/Http/Controllers/Api/Tenant/{SitePageAdminController,SitePageController}.php` |
| **8. Thanh toán sandbox?** | Snapshot nhận tiền cùng đơn (`bank_hub_payments`); IPN xác thực rồi đối chiếu tài khoản/mã/số tiền trước khi `paid`. | `backend/app/Http/Controllers/Api/BankHubIpnController.php`, `backend/app/Services/BankHubService.php` |

---

## 4. Test đọc kèm (đúng tên file hiện có)

- Định tuyến/tenant: `backend/tests/Feature/HostSeparationTest.php`, `backend/tests/Feature/TenantAccessFlowTest.php`, `backend/tests/Feature/TenantDatabaseIsolationTest.php`.
- Catalog: `backend/tests/Feature/CatalogApiTest.php`.
- Giỏ và checkout: `backend/tests/Feature/CheckoutCartFlowTest.php`, `backend/tests/Feature/Contract/CartContractTest.php`, `backend/tests/Feature/Contract/OrderContractTest.php`.
- Puck: `backend/tests/Feature/SitePageApiTest.php`, `backend/tests/Feature/SitePageAccessTest.php`.
- Nhân viên/thư mời: `backend/tests/Feature/StaffInvitationFlowTest.php`, `backend/tests/Feature/Contract/StaffContractTest.php`.
- Bank Hub: `backend/tests/Feature/BankHubCheckoutTest.php`.
- Super Admin: `backend/tests/Feature/SuperAdminAccessTest.php`, `backend/tests/Feature/Contract/SuperAdminContractTest.php`.
- Hợp đồng theo module: `backend/tests/Feature/Contract/*ContractTest.php`.

Test backend mặc định dùng SQLite. Riêng `TenantDatabaseIsolationTest` dùng các file SQLite tách biệt để chứng minh ranh giới hành vi — **không** chứng minh PostgreSQL `search_path`; phép kiểm PostgreSQL thật nằm trong ROADMAP.

---

## 5. Lệnh kiểm chứng

Tại `backend/`:

```bash
composer test          # hoặc: php artisan test
composer lint          # Pint theo phạm vi trong composer.json
php artisan test --filter=SitePage
```

Đọc thêm `backend/ROADMAP.md` để biết phép kiểm nào đã đạt và hạng mục nào còn mở (PostgreSQL hai chiều, checkout đồng thời, coverage, p95).
