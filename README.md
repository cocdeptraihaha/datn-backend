## Host Separation - Completed (2026-11-16)

- `<root-domain>` (`localhost` in dev): marketing, tenant auth, store creation, and merchant admin (`/api/admin/*`).
- `platform.<root-domain>` (`platform.localhost` in dev): superadmin auth, `/api/superadmin/*`, and the Filament panel.
- `<shop>.<root-domain>` (`lshop.localhost`): storefront, cart, checkout, and customer account APIs only. `/api/admin/*` returns 404 on tenant hosts.
- Merchant admin resolves the tenant from the authenticated user membership plus optional `X-Tenant-Id`; it no longer uses the tenant hostname. `GET /api/admin/access-context` also returns the user store list (`stores`) for the selector UI.
- Config: `TENANCY_ROOT_DOMAIN` (default `localhost`) and `TENANCY_PLATFORM_DOMAIN` (default `platform.localhost`). `tenancy.central_domains` is derived from them.
- Filament panel is bound to the platform domain with `->domain(config('tenancy.platform_domain'))`.

## Tenant Pool - Store Provisioning (2026-11-16)

- New stores claim a pre-provisioned tenant schema instead of creating one inside the request. Pool tenants are seeded before claim with one sample product and the six default Puck pages.
- Tenant statuses: `provisioning` (schema being built), `pool` (available), `active` (claimed).
- `POST /api/auth/stores` claims the oldest `pool` tenant, assigns the requested domain and owner membership. If the pool is empty it falls back to synchronous tenant creation.
- `tenant-pool:replenish` is scheduled every minute: during peak hours it refills below 3 available tenants; between 01:00–05:00 Asia/Ho_Chi_Minh it fills up to 10. A unique queued `FillTenantPool` job performs the provisioning.
- Configuration: `TENANT_POOL_MAX` (10), `TENANT_POOL_MIN` (3), `TENANT_POOL_OFFPEAK_START` (1), `TENANT_POOL_OFFPEAK_END` (5), `TENANT_POOL_TIMEZONE` (`Asia/Ho_Chi_Minh`), `TENANT_POOL_STALE_MINUTES` (60).
- Runtime requires a queue worker and the scheduler. `composer dev` now runs `queue:listen` and `schedule:work`; production needs both processes (or cron `php artisan schedule:run`).
- Existing tenants do not get sample data automatically: `php artisan tenants:seed --class=TenantSampleStoreSeeder --tenants=<tenant-id>`.
- Tenant IDs are internal (`pool` + random) and are not renamed on claim; the requested slug is used only for the domain.

## Puck Site Pages - Completed (2026-11-16)

- Added tenant migration/model `site_pages` with draft and published Puck JSON, draft/published versions and publish timestamp.
- Added merchant admin APIs under `routes/admin.php` (served on the root host): `GET /api/admin/access-context`, `GET /api/admin/site-pages`, `GET /api/admin/site-pages/{slug}`, `PUT /api/admin/site-pages/{slug}/draft`, `POST /api/admin/site-pages/{slug}/publish`.
- Added public `GET /api/site-pages/{slug}` that only returns published data and server-resolved media URLs.
- Added `site_pages.manage` for staff; owner/admin keep `*`.
- Added idempotent `TenantSitePageSeeder` and `SeedTenantSitePages` job after tenant migration. Existing tenants can be seeded with `php artisan tenants:seed --class=TenantSitePageSeeder --tenants=<tenant-id>`.
- Tests: `SitePageApiTest`, `SitePageAccessTest`; full backend suite 49 tests / 270 assertions passed on SQLite. PostgreSQL schema isolation still requires a separate run.
- Phase 5 smoke on the `lshop` PostgreSQL tenant: migration + seeder applied, 6 pages created, public/admin APIs returned 200, draft save incremented to v2, stale save returned 409, publish returned published_version 2.
- PostgreSQL two-tenant isolation check: `php artisan site-pages:verify-isolation` creates two temporary schemas, migrates them, asserts `site_pages` does not leak, then drops both schemas. Result: PASS.

## Task 36 - Completed
- Backend: Created `Review` Model and migration. Exposed Storefront API for posting reviews & getting average rating. Admin API for managing & approving reviews.
- Frontend: Created Star rating component and reviews section on product detail page (`frontend/src/app/products/[identifier]/page.tsx`). Created `/admin/reviews` page for Merchant to moderate reviews.
- Committed continuously using `cocdeptraihaha` (`firefrog2804@gmail.com`).

# DATN - E-Commerce Multi-Tenant Platform (Mô Hình MVC)

Hệ thống E-Commerce Multi-Tenant xây dựng theo mô hình kiến trúc **MVC (Model - View - Controller)** kết hợp **Multi-Tenant Schema Isolation**:
- **View**:
  - Giao diện **Next.js**: View dành cho Tenant Storefront (khách mua hàng) và Tenant Merchant Admin (chủ shop).
  - Giao diện **Laravel Blade**: View trực tiếp trên Laravel dành cho Super Admin (quản trị toàn sàn/nền tảng).
- **Controller**: Laravel Controller điều phối routing, middleware tenant resolution, RBAC, Webhooks và REST API endpoints.
- **Model**: Eloquent Models kết hợp cô lập dữ liệu theo PostgreSQL Schema-per-Tenant (`public` và `tenant_*`).

---

## 1. Sơ Đồ Kiến Trúc MVC Tổng Thể

![Kiến trúc MVC Tổng Thể](docs/architecture.svg)

---

## 2. Các Thành Phần Trong Mô Hình MVC

### 2.1 Tầng Model (Data & Business Logic)
- **Central Domain (`public` schema)**:
  - `Tenant`, `Domain`: Quản lý danh sách store, mapping domain/subdomain.
  - `User`, `UserTenant`: Lưu tài khoản nền tảng và phân quyền vai trò (`owner`, `admin`, `staff`).
  - `Plan`, `Subscription`: Quản lý gói cước dịch vụ SaaS và hạn dùng.
  - `App`, `AppInstallation`, `Webhook`, `WebhookDelivery`: Hệ sinh thái 3rd party apps & sự kiện mở rộng.
- **Tenant Domain (`tenant_*` schemas)**:
  - `Catalog & Metafields`: `Product`, `ProductVariant`, `Category`, `Collection`, `CollectionRule`, `Media`, `Metafield`, `SeoMetadata`.
  - `CRM & Khách hàng`: `Customer`, `CustomerAddress`, `CustomerSegment`, `LoyaltyTransaction`, `Review`.
  - `Cart & Checkout`: `Cart`, `CartItem`, `Checkout` (giữ phiên và snapshot tiền trước khi tạo order).
  - `Order & Ledger`: `Order`, `OrderItem`, `OrderTransaction` (Ledger), `Fulfillment`, `ShipmentTrackingEvent`, `Refund`, `OrderReturn`.
  - `Inventory Multi-Location`: `Location`, `InventoryLevel` (on_hand, committed, available, incoming), `InventoryReservation`, `StockTransfer`.
  - `Promotion & Marketing`: `Discount`, `DiscountCode`, `DiscountTarget`.
  - `Vietnam Operations & Analytics`: `Invoice` (VAT/E-invoice), `NotificationTemplate`, `NotificationLog` (Zalo/SMS), `AnalyticsEvent`, `AuditLog`.

### 2.2 Tầng Controller (Request Handling & Flow Control)
- **Tenant Resolution & Middleware**:
  - `InitializeTenancyByDomain`: Bắt host header -> tra cứu tenant -> nạp context -> switch schema.
  - `CheckTenantRole`: Kiểm tra vai trò & permission người dùng trên tenant hiện tại.
- **API Controllers (phục vụ View Next.js)**:
  - `AuthController`: Đăng ký, đăng nhập Sanctum, khởi tạo store mới.
  - `CatalogController`: Xử lý sản phẩm, biến thể, collections, metafields.
  - `CheckoutController`: Tính toán thuế, shipping, áp coupon, giữ tồn kho an toàn (`InventoryReservation`).
  - `OrderController` & `PaymentController`: Xử lý đơn, webhook IPN (VNPay, MoMo, VietQR, ZaloPay), hoàn tiền `Refund`.
  - `InventoryController`: Quản lý tồn kho đa điểm, điều chuyển hàng giữa các kho `StockTransfer`.
- **Super Admin Controllers (phục vụ View Blade)**:
  - Điều phối và render view quản trị sàn, quản lý gói dịch vụ SaaS, duyệt ứng dụng bên thứ 3.

---

## 3. Cấu Trúc Thư Mục Backend

```
app/
├── Http/
│   ├── Controllers/
│   │   ├── Api/
│   │   │   ├── Central/        # Auth, Store Provisioning, Webhook Dispatcher
│   │   │   └── Tenant/         # Catalog, Collections, Checkout, Order, Inventory, Discount, Invoicing
│   │   └── Admin/              # Controllers phục vụ View Blade cho Super Admin
│   └── Middleware/             # Middleware Tenant Resolution & RBAC
├── Models/
│   ├── Central/                # Tenant, Domain, User, Plan, App, Webhook
│   └── Tenant/                 # Product, Collection, Metafield, Order, Fulfillment, InventoryLevel,...
├── Services/                   # Business Services (Pricing, InventoryReservation, VNPay, GHN, ZaloZNS)
resources/
└── views/
    ├── admin/                  # Blade Views dành cho Super Admin
    └── welcome.blade.php
routes/
├── api.php                     # Central API Routes (Auth, Store Provisioning, App OAuth)
├── tenant.php                  # Tenant API Routes (Storefront & Customer)
├── admin.php                   # Merchant Admin Routes (root host)
└── web.php                     # Web Routes phục vụ Super Admin Blade Views
```

---

## 4. Lộ Trình Phát Triển Backend (Roadmap)

- [x] **Phase 1: Foundation**: Laravel 11/13, PostgreSQL Schema-per-Tenant, Redis/Valkey (`predis`), `stancl/tenancy`.
- [x] **Phase 2: Central Auth & RBAC Core**: Đăng ký, đăng nhập Sanctum, liên kết `users` - `tenants`.
- [x] **Phase 3: Core Catalog Migrations**: Bảng sản phẩm, danh mục, thuộc tính EAV cơ bản.
- [x] **Phase 4: Advanced Catalog & Extensibility (Shopify-like)**:
  - [x] Controller & Routes Category CRUD & Nested Tree (`TenantCategoryController`).
  - [x] Controller & Routes EAV Attributes & Values CRUD (`TenantAttributeController`).
  - [x] Controller & Routes Product & SKU Variants CRUD (`TenantAdminProductController`).
  - [x] Migration & Model `media`, `product_images` (`TenantMediaController`).
- [x] **Super Admin Platform APIs & Filament Panel**:
  - [x] Middleware `EnsureIsSuperAdmin` và `FilamentUser` interface bảo vệ quyền truy cập Super Admin.
  - [x] Dashboard metrics, SaaS plans CRUD, quản lý tenants (Active/Suspended), gán subscriptions và quản lý Super Admin users.
  - [x] Tích hợp **Filament v3 Admin Panel** tại `/superadmin` (Dashboard widgets, Resources: `TenantResource`, `PlanResource`, `UserResource`).
- [x] **Tenant Merchant Admin Order Management**:
  - [x] Controller & Routes Order listing, filtering, order detail (`TenantAdminOrderController`).
  - [x] Tự động hoàn trả tồn kho SKU (`stock_quantity`) khi hủy đơn hàng.
  - [x] Dashboard thống kê doanh thu, đơn hàng, KPI trend, và top products theo từng tenant.
- [x] **Phase 5: Multi-Location Inventory & Stock Safety Migrations & Models**:
  - [x] Migration & Models `locations`, `inventory_levels` (`on_hand`, `committed`, `available`, `incoming`).
  - [x] Migration & Model `inventory_reservations` (Khóa giữ chỗ tồn kho khi checkout chống overselling).
  - [x] Migration & Models `stock_transfers`, `stock_transfer_items`, `inventory_movements` (Sổ cái biến động kho và điều chuyển nội bộ).
- [ ] **Phase 5.1: Inventory Services & Merchant Admin APIs**:
  - [ ] Controller & Routes quản lý Locations CRUD (`TenantAdminLocationController`).
  - [ ] Controller & Routes cập nhật tồn kho đa điểm, điều chuyển kho (`StockTransferService`).
  - [ ] Logic `InventoryReservation`: Khóa giữ hàng tạm thời khi checkout, auto-release khi timeout.
- [ ] **Phase 6: Checkout Engine & Payment Ledger** (Đang triển khai):
  - [x] Module `checkouts` & `carts`: Tách biệt giỏ hàng & phiên thanh toán, tính toán discount/tax/ship trước khi tạo order.
  - [ ] Migration & Service `orders`, `order_items`, `order_transactions` (Đã xong Order/OrderItem, thiếu Ledger).
  - [ ] Tích hợp Payment Gateway VN: VNPay IPN Webhook (Đã xong), MoMo, VietQR, ZaloPay, COD.
- [ ] **Phase 7: Split Fulfillment & Vietnam Logistics**:
  - [ ] Migration `fulfillments`, `fulfillment_items`, `shipment_tracking_events`.
  - [ ] Tích hợp API đối tác vận chuyển Việt Nam: GHN, GHTK, Viettel Post (tạo vận đơn & nhận webhook tracking).
  - [x] Tách riêng phân hệ `refunds` (hoàn tiền) và `order_returns` (RMA nhập lại kho).
- [x] **Phase 8: Advanced Promotion Engine & CRM**:
  - [x] Hệ thống `discounts` linh hoạt: Percentage, Fixed Amount, Free Shipping, Buy X Get Y (BOGO).
  - [x] `customer_segments` & dynamic rules phục vụ remarketing.
  - [x] Sổ điểm thưởng (`loyalty_points`) thành viên.
- [x] **Phase 9: Vietnam Operations, Notifications & Analytics**:
  - [x] Module `invoices`: Xuất hóa đơn bán hàng & kết nối Hóa đơn điện tử VAT (Viettel/Misa).
  - [x] Module `notifications`: Gửi thông báo đơn hàng qua Zalo ZNS, SMS Brandname, Email Queue.
  - [ ] Ingest `analytics_events`: Tracking hành vi phễu chuyển đổi (Product View -> Cart -> Checkout -> Purchase).
- [x] **Phase 10: App Platform & Webhook Ecosystem (Commerce Platform)**:
  - [x] Xây dựng OAuth 2.0 Provider cho bên thứ ba cài app vào shop (`apps`, `app_installations`).
  - [x] Xây dựng giao diện quản lý App (`AppResource`) cho SuperAdmin (client_id, secret, scopes, duyệt trạng thái).
  - [x] Webhook Event Bus (`webhooks`, `webhook_deliveries` với queue retry tự động).
- [x] **Phase 11: Super Admin Blade/Filament Portal**: Giao diện quản lý toàn bộ tenant, subscriptions, duyệt app store, cấu hình SaaS (Zalo, SMTP, Invoices), tích hợp Log Viewer.
