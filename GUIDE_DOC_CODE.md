# Hướng Dẫn Đọc Hiểu Mã Nguồn Đồ Án E-Commerce Multi-Tenant (Mô Hình MVC)

Tài liệu hướng dẫn lộ trình đọc hiểu code theo mô hình kiến trúc **MVC (Model - View - Controller)** kết hợp **Multi-Tenant Database Isolation**, phục vụ bảo vệ đồ án tốt nghiệp.

---

## 1. Phân Tích Mô Hình MVC Trong Hệ Thống

Hệ thống triển khai theo mô hình **MVC phân tán (Distributed MVC Architecture)**:

```
                                  [ VIEW LAYER ]
   ┌─────────────────────────────────────┬─────────────────────────────────────┐
   │         Next.js Frontend            │      Laravel Blade / Web View       │
   │  - Storefront: Khách hàng mua sắm   │  - Super Admin Dashboard (Central)  │
   │  - Tenant Admin: Chủ cửa hàng (SaaS)│  - Quản trị toàn bộ tenant & system │
   └──────────────────┬──────────────────┴──────────────────┬──────────────────┘
                      │ REST API (JSON)                     │ Server-Side Rendered
                      ▼                                     ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│                            [ CONTROLLER LAYER ]                              │
│  - Central Controllers (App\Http\Controllers\Api\AuthController)             │
│  - Tenant Controllers (TenantProductController, TenantAdminController, ...)  │
│  - Middleware Pipeline: Tenant Resolution, RBAC, Auth Sanctum                │
└──────────────────────────────────────┬───────────────────────────────────────┘
                                       │
                                       ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│                              [ MODEL LAYER ]                                 │
│  ┌───────────────────────────────────┬────────────────────────────────────┐  │
│  │     Central Models (public)       │      Tenant Models (tenant_*)      │  │
│  │  - Tenant, Domain                 │  - Product, Category               │  │
│  │  - User, UserTenant (RBAC)        │  - ProductVariant, Attribute (EAV) │  │
│  │  - PersonalAccessToken            │  - Inventory, Cart, Order          │  │
│  └───────────────────────────────────┴────────────────────────────────────┘  │
│  - Database Isolation: PostgreSQL Schema-per-Tenant + Redis Cache/Queue      │
└──────────────────────────────────────────────────────────────────────────────┘
```

### Chi tiết 3 tầng MVC:

1. **Model (Mô hình dữ liệu & Nghiệp vụ cốt lõi)**:
   - **Central Models** (`app/Models/Tenant.php`, `User.php`, `UserTenant.php`): Quản lý người dùng nền tảng, định tuyến domain và phân quyền tenant.
   - **Tenant Business Models** (`app/Models/Product.php`, `Category.php`, `ProductVariant.php`, `Attribute.php`,...): Chứa toàn bộ logic nghiệp vụ E-Commerce, quan hệ EAV và cô lập dữ liệu theo từng Schema riêng biệt.
2. **View (Giao diện hiển thị người dùng)**:
   - **Frontend Next.js (App Router)**: Đóng vai trò View cho **Tenant Storefront** (khách mua hàng xem sản phẩm, giỏ hàng, đặt hàng) và **Tenant Admin** (chủ shop quản lý kho, sản phẩm, đơn hàng).
   - **Laravel Blade / Views (`resources/views/`)**: Đóng vai trò View cho **Super Admin** (Quản trị viên nền tảng theo dõi danh sách tenant, cấu hình hệ thống, thống kê doanh thu toàn sàn).
3. **Controller (Điều phối luồng & Xử lý request)**:
   - Tiếp nhận request từ cả View Next.js (qua REST API) và View Blade.
   - Gọi Middleware phân giải Tenant (`InitializeTenancyByDomain`), xác thực (`auth:sanctum`), phân quyền (`tenant.role`).
   - Tương tác với Model và trả về dữ liệu (JSON cho Next.js hoặc View Response cho Super Admin).
   - Tổ chức Controller:
     - `app/Http/Controllers/Api/AuthController.php` (Central)
     - `app/Http/Controllers/Api/Tenant/TenantProductController.php` (Tenant Catalog)
     - `app/Http/Controllers/Api/Tenant/TenantAdminController.php` (Tenant Dashboard)
     - `app/Http/Controllers/Api/Tenant/TenantInfoController.php` (Tenant Info)

---

## 2. Lộ Trình 5 Bước Đọc Hiểu Code (Theo Luồng MVC)

### Bước 1: Khởi Động Multi-Tenancy Engine (Core Resolution)
Đọc cách Controller và Middleware nhận diện ngữ cảnh tenant trước khi chạm vào Model:
1. `backend/config/tenancy.php`: Cấu hình driver database, middleware pipeline, tiền tố schema.
2. `backend/app/Providers/TenancyServiceProvider.php`: Khai báo event hooks tự động tạo/xóa schema dữ liệu khi tạo/xóa tenant.
3. `backend/app/Models/Tenant.php`: Model trung tâm đại diện cho từng Store.

### Bước 2: Tầng Model & Thiết Kế Cơ Sở Dữ Liệu (Central vs Tenant Models)
Nắm vững cấu trúc Model và phân chia Schema:
1. **Central Models & Migrations (`backend/database/migrations/`):**
   - `Tenant`, `Domain`: Quản lý store và mapping domain.
   - `User`, `UserTenant`: Tài khoản và phân quyền đa store (`owner`, `admin`, `staff`).
   - `PersonalAccessToken`: Quản lý phiên đăng nhập Sanctum.
2. **Tenant Models & Migrations (`backend/database/migrations/tenant/`):**
   - Catalog & EAV Models: `Category`, `Product`, `ProductVariant`, `Attribute`, `AttributeValue`, `VariantAttributeValue`.
   - Inventory & Order Models: `Inventory`, `Cart`, `CartItem`, `Order`, `OrderItem`.

### Bước 3: Tầng Controller & Phân Luồng Định Tuyến (Routing & Middleware)
Xem cách Controller điều phối request giữa Central và Tenant:
1. **Central API Routes (`backend/routes/api.php`):**
   - `AuthController`: Đăng ký, đăng nhập, khởi tạo Store mới (`POST /api/auth/stores`).
2. **Tenant API Routes (`backend/routes/tenant.php`):**
   - `InitializeTenancyByDomain` + `PreventAccessFromCentralDomains`.
   - `TenantInfoController`: Lấy thông tin store (`GET /api/tenant-info`).
   - `TenantProductController`: Lấy catalog (`GET /api/products`).
   - `TenantAdminController`: Quản trị store (`GET /api/admin/dashboard`) bảo vệ bởi `tenant.role:owner,admin`.
3. **Super Admin Web Routes (`backend/routes/web.php`):**
   - Quản trị nền tảng dành cho Super Admin (kết nối trực tiếp Controller với Blade Views).

### Bước 4: Tầng View (Next.js cho Tenant & Blade cho Super Admin)
1. **Next.js View (`frontend/src/`):**
   - `src/app/(storefront)`: View hiển thị danh mục, chi tiết sản phẩm, giỏ hàng cho khách mua.
   - `src/app/(admin)`: View Dashboard cho chủ cửa hàng (Tenant Merchant).
   - `src/middleware.ts`: Phân giải subdomain chuyển hướng đúng View.
2. **Laravel Blade View (`backend/resources/views/`):**
   - Quản trị Super Admin hệ thống trung tâm.

### Bước 5: Đọc Test Cases Kiểm Chứng Toàn Diện
1. `backend/tests/Feature/TenantResolutionTest.php`: Kiểm tra phân giải đúng Model/Schema theo domain.
2. `backend/tests/Feature/CentralAuthAndRbacTest.php`: Kiểm tra Controller Auth và phân quyền User - Tenant.
3. `backend/tests/Feature/TenantCatalogEavTest.php`: Kiểm tra Model Catalog EAV và cô lập dữ liệu tuyệt đối giữa các tenant.

---

## 3. Các Câu Hỏi Trọng Tâm Khi Phản Biện ĐATN

| Câu hỏi | Điểm mấu chốt để trả lời | File code dẫn chứng |
|---------|--------------------------|---------------------|
| **1. Hệ thống áp dụng mô hình kiến trúc gì?** | Mô hình **MVC phân tán**: Controller & Model nằm ở Laravel Backend, View phân tách thành Next.js (cho Tenant & Khách) và Blade Views (cho Super Admin). | `backend/README.md`, `frontend/README.md` |
| **2. View của khách và chủ shop hoạt động thế nào?** | View xây dựng bằng Next.js App Router, nhận diện subdomain qua Next.js Middleware và giao tiếp với Controller qua REST API kèm header `Host`. | `frontend/src/middleware.ts`, `backend/routes/tenant.php` |
| **3. View của Super Admin nằm ở đâu?** | View của Super Admin quản trị nền tảng đặt tại Laravel (Blade template) kết nối trực tiếp Central Controller. | `backend/routes/web.php`, `backend/resources/views/` |
| **4. Tầng Model xử lý bài toán đa ngành hàng ra sao?** | Áp dụng mô hình EAV (Entity - Attribute - Value) trên Model `Product`, `ProductVariant`, `Attribute` giúp lưu linh hoạt mọi biến thể mà không cần sửa schema. | `backend/database/migrations/tenant/2026_01_01_000001_create_catalog_tables.php` |
| **5. Làm thế nào để đảm bảo cô lập dữ liệu giữa các View của tenant?** | Middleware Controller tự động chuyển `search_path` sang schema riêng của từng tenant, ngăn chặn tuyệt đối rò rỉ dữ liệu giữa các store. | `backend/tests/Feature/TenantCatalogEavTest.php` |

---

## 4. Lệnh Kiểm Chứng & Chạy Thử

Tại thư mục `backend/`:
```bash
php artisan test
```
