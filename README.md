# DATN - E-Commerce Multi-Tenant Platform (Mô Hình MVC)

Hệ thống E-Commerce Multi-Tenant xây dựng theo mô hình kiến trúc **MVC (Model - View - Controller)** kết hợp **Multi-Tenant Schema Isolation**:
- **View**:
  - Giao diện **Next.js**: View dành cho Tenant Storefront (khách mua hàng) và Tenant Merchant Admin (chủ shop).
  - Giao diện **Laravel Blade**: View trực tiếp trên Laravel dành cho Super Admin (quản trị toàn sàn/nền tảng).
- **Controller**: Laravel Controller điều phối routing, middleware tenant resolution, RBAC, Webhooks và REST API endpoints.
- **Model**: Eloquent Models kết hợp cô lập dữ liệu theo PostgreSQL Schema-per-Tenant (`public` và `tenant_*`).

---

## 1. Sơ Đồ Kiến Trúc MVC Tổng Thể

```
                                  [ VIEW LAYER ]
   ┌─────────────────────────────────────┬─────────────────────────────────────┐
   │         Next.js Frontend            │       Laravel Blade Views           │
   │  - Storefront: Khách mua sắm        │  - Super Admin Portal               │
   │  - Tenant Admin: Quản lý shop       │  - Quản trị toàn bộ tenant/hệ thống │
   └──────────────────┬──────────────────┴──────────────────┬──────────────────┘
                      │ REST API                            │ Server-Side Render
                      ▼                                     ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│                            [ CONTROLLER LAYER ]                              │
│                      (Laravel Controllers & Middleware)                      │
│                                                                              │
│  ├── Central Controllers: AuthController, SuperAdminController, AppController│
│  ├── Tenant Controllers: Catalog, Checkout, Order, Inventory, Discount,...   │
│  └── Middleware Pipeline: IdentifyTenant, CheckTenantRole, Auth Sanctum      │
└──────────────────────────────────────┬───────────────────────────────────────┘
                                       │
                                       ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│                              [ MODEL LAYER ]                                 │
│                               (Domain Models)                                │
│                                                                              │
│  ├── Central Models (public schema): Tenant, Domain, User, Plan, App, Webhook│
│  └── Tenant Models (tenant_* schema): Catalog, Orders, Inventory, Discounts  │
└──────────────────────┬───────────────────────────────────────┬───────────────┘
                       │                                       │
                       ▼                                       ▼
             ┌───────────────────┐                   ┌───────────────────┐
             │ PostgreSQL (Aiven)│                   │Redis/Valkey(Aiven)│
             │ Schema Isolation  │                   │Cache / Queue Jobs │
             └───────────────────┘                   └───────────────────┘
```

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
├── tenant.php                  # Tenant API Routes (Storefront & Merchant Admin)
└── web.php                     # Web Routes phục vụ Super Admin Blade Views
```

---

## 4. Lộ Trình Phát Triển Backend (Roadmap)

- [x] **Phase 1: Foundation**: Laravel 11/13, PostgreSQL Schema-per-Tenant, Redis/Valkey (`predis`), `stancl/tenancy`.
- [x] **Phase 2: Central Auth & RBAC Core**: Đăng ký, đăng nhập Sanctum, liên kết `users` - `tenants`.
- [x] **Phase 3: Core Catalog Migrations**: Bảng sản phẩm, danh mục, thuộc tính EAV cơ bản.
- [ ] **Phase 4: Advanced Catalog & Extensibility (Shopify-like)**:
  - [ ] Migration & Model `collections`, `collection_rules`, `collection_products`.
  - [ ] Migration & Model `metafield_definitions`, `metafields` (EAV custom fields động).
  - [ ] Migration & Model `media`, `seo_metadata` (OpenGraph, Schema.org).
- [ ] **Phase 5: Multi-Location Inventory & Stock Safety**:
  - [ ] Migration & Model `locations`, `inventory_levels` (on_hand, committed, available, incoming).
  - [ ] Logic `InventoryReservation`: Khóa giữ hàng tạm thời khi checkout, auto-release khi timeout.
  - [ ] Migration & Service `stock_transfers`, `inventory_movements` (Audit trail kho).
- [ ] **Phase 6: Checkout Engine & Payment Ledger**:
  - [ ] Module `checkouts`: Tách biệt giỏ hàng & phiên thanh toán, tính toán discount/tax/ship trước khi tạo order.
  - [ ] Migration & Service `orders`, `order_items`, `order_transactions` (Ledger: Authorization, Capture, Refund).
  - [ ] Tích hợp Payment Gateway VN: VNPay IPN Webhook, MoMo, VietQR, ZaloPay, COD.
- [ ] **Phase 7: Split Fulfillment & Vietnam Logistics**:
  - [ ] Migration `fulfillments`, `fulfillment_items`, `shipment_tracking_events`.
  - [ ] Tích hợp API đối tác vận chuyển Việt Nam: GHN, GHTK, Viettel Post (tạo vận đơn & nhận webhook tracking).
  - [ ] Tách riêng phân hệ `refunds` (hoàn tiền) và `order_returns` (RMA nhập lại kho).
- [ ] **Phase 8: Advanced Promotion Engine & CRM**:
  - [ ] Hệ thống `discounts` linh hoạt: Percentage, Fixed Amount, Free Shipping, Buy X Get Y (BOGO).
  - [ ] `customer_segments` & dynamic rules phục vụ remarketing.
  - [ ] `loyalty_transactions`: Sổ cái tích điểm và tiêu điểm thành viên.
- [ ] **Phase 9: Vietnam Operations, Notifications & Analytics**:
  - [ ] Module `invoices`: Xuất hóa đơn bán hàng & kết nối Hóa đơn điện tử VAT (Viettel/Misa).
  - [ ] Module `notifications`: Gửi thông báo đơn hàng qua Zalo ZNS, SMS Brandname, Email Queue.
  - [ ] Ingest `analytics_events`: Tracking hành vi phễu chuyển đổi (Product View -> Cart -> Checkout -> Purchase).
- [ ] **Phase 10: App Platform & Webhook Ecosystem (Commerce Platform)**:
  - [ ] Xây dựng OAuth 2.0 Provider cho bên thứ ba cài app vào shop (`apps`, `app_installations`).
  - [ ] Webhook Event Bus (`webhooks`, `webhook_deliveries` với queue retry tự động).
- [ ] **Phase 11: Super Admin Blade Portal**: Giao diện Blade quản lý toàn bộ tenant, subscriptions, duyệt app store.
