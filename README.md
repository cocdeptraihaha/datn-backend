# DATN - E-Commerce Multi-Tenant Platform (Mô Hình MVC)

Hệ thống E-Commerce Multi-Tenant xây dựng theo mô hình kiến trúc **MVC (Model - View - Controller)** kết hợp **Multi-Tenant Schema Isolation**:
- **View**:
  - Giao diện **Next.js**: View dành cho Tenant Storefront (khách mua hàng) và Tenant Merchant Admin (chủ shop).
  - Giao diện **Laravel Blade**: View trực tiếp trên Laravel dành cho Super Admin (quản trị toàn sàn/nền tảng).
- **Controller**: Laravel Controller điều phối routing, middleware tenant resolution, RBAC và trả về dữ liệu/view.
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
│  ├── Central Controllers: AuthController, SuperAdminController               │
│  ├── Tenant Controllers: ProductController, CategoryController, Order,...    │
│  └── Middleware Pipeline: IdentifyTenant, CheckTenantRole, Auth Sanctum      │
└──────────────────────────────────────┬───────────────────────────────────────┘
                                       │
                                       ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│                              [ MODEL LAYER ]                                 │
│                               (Domain Models)                                │
│                                                                              │
│  ├── Central Models (public schema): Tenant, Domain, User, UserTenant        │
│  └── Tenant Models (tenant_* schema): Category, Product, Variant, Inventory  │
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
  - `Tenant`: Quản lý danh sách store, schema liên kết.
  - `Domain`: Quản lý mapping tên miền/subdomain vào từng tenant.
  - `User`, `UserTenant`: Lưu tài khoản nền tảng và phân quyền vai trò (`owner`, `admin`, `staff`).
  - `PersonalAccessToken`: Quản lý token xác thực Sanctum cho phiên đa tenant.
- **Tenant Domain (`tenant_*` schemas)**:
  - `Category`, `Product`, `ProductVariant`: Danh mục và sản phẩm đa biến thể.
  - `Attribute`, `AttributeValue`, `VariantAttributeValue`: Thiết kế EAV linh hoạt cho nhiều ngành hàng.
  - `Inventory`, `Cart`, `Order`: Quản lý tồn kho, giỏ hàng và đơn hàng độc lập theo từng store.

### 2.2 Tầng Controller (Request Handling & Flow Control)
- **Tenant Resolution & Middleware**:
  - `InitializeTenancyByDomain`: Bắt host header -> tra cứu tenant -> nạp tenant context -> chuyển schema DB.
  - `CheckTenantRole`: Kiểm tra vai trò của người dùng trên tenant hiện tại.
- **API Controllers (phục vụ View Next.js)**:
  - `AuthController`: Tiếp nhận đăng ký, đăng nhập, khởi tạo cửa hàng mới.
  - `ProductController` / Tenant Endpoints: Cung cấp API Catalog, Cart, Checkout cho Next.js View.
- **Super Admin Controllers (phục vụ View Blade)**:
  - Điều phối và render view quản trị sàn, theo dõi trạng thái các tenant, cấu hình toàn hệ thống.

### 2.3 Tầng View (User Interface)
- **View Next.js (`frontend/`)**:
  - Phục vụ Tenant Storefront (khách hàng) và Tenant Admin Portal (chủ shop).
  - Tích hợp qua REST API, tự động gắn `Host` header theo domain store.
- **View Laravel Blade (`resources/views/`)**:
  - Phục vụ Super Admin quản trị nền tảng trực tiếp từ ứng dụng Laravel.

---

## 3. Cấu Trúc Thư Mục Backend

```
app/
├── Http/
│   ├── Controllers/
│   │   ├── Api/             # Controllers phục vụ View Next.js (Central & Tenant API)
│   │   └── Admin/           # Controllers phục vụ View Blade cho Super Admin
│   └── Middleware/          # Middleware kiểm tra Tenant & RBAC
├── Models/
│   ├── Tenant.php           # Model trung tâm
│   ├── Domain.php           # Model phân giải tên miền
│   ├── User.php             # Model người dùng
│   ├── UserTenant.php       # Model phân quyền Role
│   ├── Product.php          # Model sản phẩm tenant
│   ├── ProductVariant.php   # Model biến thể sản phẩm
│   └── Category.php         # Model danh mục sản phẩm
resources/
└── views/
    ├── admin/               # Blade Views dành cho Super Admin
    └── welcome.blade.php
routes/
├── api.php                  # Central API Routes (Auth, Store Provisioning)
├── tenant.php               # Tenant API Routes (Storefront & Merchant Admin)
└── web.php                  # Web Routes phục vụ Super Admin Blade Views
```

---

## 4. Lộ Trình Triển Khai (Roadmap)

- [x] **Phase 1: Foundation**: Thiết lập Laravel 11, PostgreSQL (Aiven Cloud), Redis/Valkey (`predis`).
- [x] **Phase 2: Multi-Tenancy Core & Model Setup**: Multi-tenant database schema isolation, tenant migrations.
- [x] **Phase 3: Central Auth & RBAC Controller/Model**: Đăng ký, đăng nhập Sanctum, liên kết User - Tenant.
- [x] **Phase 4: Tenant Catalog & EAV Models**: Migration và Eloquent Models cho sản phẩm, biến thể đa ngành hàng.
- [ ] **Phase 5: Super Admin Blade Views**: Xây dựng giao diện Blade cho Super Admin quản trị toàn bộ tenant.
- [ ] **Phase 6: Next.js View Integration**: Tích hợp giao diện Storefront & Merchant Admin qua API.
