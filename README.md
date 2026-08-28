# DATN - E-Commerce Multi-Tenant Backend (Laravel)

Hệ thống Backend phục vụ nền tảng thương mại điện tử Multi-Tenant (mô hình SaaS tương tự Shopify), hỗ trợ phân tách dữ liệu độc lập giữa các cửa hàng dựa trên kiến trúc **Schema-per-Tenant**.

---

## 1. Vai Trò Trong Đồ Án (Role in Graduation Thesis)

- **Platform & Tenant Provisioning Engine**: Quản lý tạo mới tenant, tự động khởi tạo PostgreSQL Schema riêng biệt (`tenant_*`) và chạy migration độc lập.
- **Dynamic Tenant Resolver**: Phân giải domain/subdomain từ HTTP Request để chuyển ngữ cảnh dữ liệu (`SET search_path TO "tenant_name", public`) theo thời gian thực.
- **Business Logic & API Core**: Cung cấp toàn bộ RESTful API cho quản lý danh mục (Category), sản phẩm & biến thể (Product/Variants), giỏ hàng (Cart), tồn kho (Inventory) và đơn hàng (Order).
- **Tenant-Aware Asynchronous Processing**: Xử lý cache và hàng đợi (Queue Job) tách biệt theo `tenant_id` nhằm đảm bảo an toàn và bảo mật dữ liệu tuyệt đối.

---

## 2. Tech Stack Sử Dụng

- **Core Framework**: Laravel 11.x (PHP 8.3+)
- **Primary Database**: PostgreSQL (Aiven Cloud)
  - Mô hình cô lập: **Schema-per-Tenant** (bảng quản trị hệ thống ở `public`, bảng kinh doanh ở `tenant_*`).
- **Cache & Memory Store**: Redis / Valkey (Aiven Cloud) qua thư viện `predis/predis` (hỗ trợ mã hóa kết nối TLS).
- **Queue / Background Jobs**: Laravel Queue (Database / Redis driver) với cơ chế Tenant-Aware Execution.
- **Authentication**: Laravel Sanctum / JWT (Centralized User Management ở `public.users` + Membership `user_tenants`).

---

## 3. Cấu Trúc Dự Án (Project Structure)

```
backend/
├── app/
│   ├── Http/
│   │   ├── Controllers/Api/   # API Controllers cho Public & Tenant
│   │   └── Middleware/        # IdentifyTenant Middleware (Dynamic search_path)
│   ├── Models/
│   │   ├── Central/           # Model: Tenant, Domain, User
│   │   └── Tenant/            # Model: Product, Variant, Order, Category
│   ├── Services/Tenant/       # TenantContext, TenantManager, TenantProvisioner
│   └── Jobs/                  # TenantAwareJob base class
├── config/                    # Cấu hình database, redis, app
├── database/
│   ├── migrations/            # Migration cho schema 'public'
│   └── tenant/migrations/     # Migration riêng cho schema 'tenant_*'
└── ROADMAP.md                 # Tài liệu lộ trình chi tiết 10 phase
```

---

## 4. Lộ Trình Phát Triển Ngắn Hạn (Short-Term Roadmap)

- [x] **Phase 1: Foundation**: Thiết lập Laravel 11, PostgreSQL, Redis/Valkey (Predis + TLS), Git repo.
- [ ] **Phase 2: Multi-Tenancy Core**:
  - [ ] Migration tạo bảng `tenants` và `domains` trên schema `public`.
  - [ ] Xây dựng bộ ba Service: `TenantContext`, `TenantManager`, `TenantProvisioner`.
  - [ ] Xây dựng Middleware `IdentifyTenant` (phân giải subdomain -> đổi `search_path`).
  - [ ] Thiết lập cấu trúc migration riêng cho tenant tại `database/tenant/migrations`.
- [ ] **Phase 3: Authentication & Authorization**:
  - [ ] Đăng ký / đăng nhập tài khoản Platform (`public.users`).
  - [ ] API tạo Store mới + Provisioning Schema tự động + gán quyền Owner (`user_tenants`).
  - [ ] Phân quyền Role-based Access Control (Owner, Admin, Staff).
- [ ] **Phase 4: Catalog & Product Engine**:
  - [ ] Quản lý Danh mục (Categories).
  - [ ] Quản lý Sản phẩm đa biến thể (Product, Variants, Attributes).
