# Lộ Trình Phát Triển Hệ Thống E-Commerce Multi-Tenant (Schema-per-Tenant)

## 1. Tổng Quan Kiến Trúc (Architecture Overview)

```
                    ┌─────────────────────────┐
                    │    Next.js Frontend     │
                    │ (admin.shop.com / shop) │
                    └────────────┬────────────┘
                                 │
                            HTTP / API
                                 │
                                 ▼
                    ┌─────────────────────────┐
                    │     Laravel Backend     │
                    │   IdentifyTenant (MW)   │
                    │   TenantContext (Ctx)   │
                    │   TenantManager (Svc)   │
                    └────────────┬────────────┘
                                 │
                ┌────────────────┴────────────────┐
                ▼                                 ▼
       PostgreSQL (public)             PostgreSQL (tenant_*)
       ┌─────────────────┐             ┌─────────────────┐
       │ tenants         │             │ products        │
       │ domains         │             │ product_variants│
       │ users           │             │ categories      │
       │ user_tenants    │             │ orders / items  │
       └─────────────────┘             │ carts / items   │
                                       │ inventories     │
                                       └─────────────────┘
```

---

## 2. Thiết Kế Cơ Sở Dữ Liệu (Database Schema)

### 2.1 Schema `public` (Platform Control Plane)

- **`tenants`**
  - `id` (bigint, pk)
  - `name` (string)
  - `slug` (string, unique)
  - `schema_name` (string, unique) — ví dụ: `tenant_abc`
  - `status` (string) — `active`, `suspended`
  - `created_at`, `updated_at` (timestamps)

- **`domains`**
  - `id` (bigint, pk)
  - `tenant_id` (fk -> tenants.id, on delete cascade)
  - `domain` (string, unique) — ví dụ: `abc.localhost`, `abc-store.com`
  - `type` (enum) — `subdomain`, `custom`
  - `is_primary` (boolean, default true)
  - `created_at`, `updated_at` (timestamps)

- **`users`** (Central Auth)
  - `id` (bigint, pk)
  - `name` (string)
  - `email` (string, unique)
  - `password` (string)
  - `created_at`, `updated_at` (timestamps)

- **`user_tenants`** (Cross-tenant Membership)
  - `id` (bigint, pk)
  - `user_id` (fk -> users.id)
  - `tenant_id` (fk -> tenants.id)
  - `role` (string) — `owner`, `admin`, `staff`
  - `created_at`, `updated_at` (timestamps)
  - Unique index: `(user_id, tenant_id)`

---

### 2.2 Schema `tenant_*` (Tenant Data Plane)

> **Quy tắc**: Tuyệt đối không thêm cột `tenant_id` trong các bảng thuộc schema tenant. Dữ liệu được cách ly vật lý theo schema.

- **`categories`**: `id`, `name`, `slug`, `parent_id`, `timestamps`
- **`products`**: `id`, `name`, `slug`, `description`, `price`, `status`, `timestamps`
- **`product_variants`**: `id`, `product_id`, `sku`, `price`, `stock_quantity`, `timestamps`
- **`attributes`**: `id`, `name` (Size, Color), `timestamps`
- **`attribute_values`**: `id`, `attribute_id`, `value` (S, M, Red, Blue)
- **`variant_attributes`**: `variant_id`, `attribute_value_id`
- **`inventories`**: `id`, `variant_id`, `quantity`, `reserved_quantity`, `timestamps`
- **`customers`**: `id`, `name`, `email`, `phone`, `password`, `timestamps`
- **`carts`**: `id`, `customer_id` (nullable), `session_id`, `timestamps`
- **`cart_items`**: `id`, `cart_id`, `variant_id`, `quantity`, `price`
- **`orders`**: `id`, `customer_id`, `code`, `total_amount`, `status`, `payment_status`, `timestamps`
- **`order_items`**: `id`, `order_id`, `variant_id`, `quantity`, `unit_price`, `total_price`

---

## 3. Cấu Trúc Mã Nguồn Backend (Laravel)

```
app/
├── Http/
│   ├── Controllers/
│   │   ├── Api/
│   │   │   ├── TenantController.php
│   │   │   ├── AuthController.php
│   │   │   ├── ProductController.php
│   │   │   └── OrderController.php
│   └── Middleware/
│       └── IdentifyTenant.php
├── Models/
│   ├── Central/          # Models trên public schema
│   │   ├── Tenant.php
│   │   ├── Domain.php
│   │   └── User.php
│   └── Tenant/           # Models trên tenant schema
│       ├── Product.php
│       ├── ProductVariant.php
│       ├── Category.php
│       └── Order.php
├── Services/
│   └── Tenant/
│       ├── TenantContext.php       # Singleton giữ state tenant hiện tại
│       ├── TenantManager.php       # Quản lý schema & switch search_path
│       └── TenantProvisioner.php   # Quy trình khởi tạo schema + migrate
└── Jobs/
    └── TenantAwareJob.php          # Base job tự động set search_path
database/
├── migrations/                     # Public migrations
│   ├── 0001_01_01_000000_create_users_table.php
│   ├── 2026_01_01_000001_create_tenants_table.php
│   └── 2026_01_01_000002_create_domains_table.php
└── tenant/migrations/              # Tenant migrations
    ├── 2026_01_01_000001_create_categories_table.php
    ├── 2026_01_01_000002_create_products_table.php
    └── 2026_01_01_000003_create_orders_table.php
```

---

## 4. Nguyên Tắc Cốt Lõi (Multi-Tenant Core Rules)

### 4.1 Cơ Chế PostgreSQL Search Path
```php
DB::statement("SET search_path TO \"{$tenant->schema_name}\", public");
```

### 4.2 Reset Search Path sau mỗi Request / Job
Tránh memory leak / dirty connection khi dùng queue worker hoặc long-running process:
```php
DB::statement("SET search_path TO public");
```

### 4.3 Redis Phải Tenant-Aware
Tất cả key cache/session phải có tiền tố tenant:
```php
$cacheKey = "tenant:{$tenantId}:products";
```

### 4.4 Queue Phải Tenant-Aware
Job lưu `tenant_id` khi dispatch. Khi worker chạy:
1. Load `Tenant` từ `tenant_id`.
2. Chạy `TenantManager::switchToTenant($tenant)`.
3. Xử lý nghiệp vụ.
4. Chạy `TenantManager::resetToPublic()` khi kết thúc job.

---

## 5. Lộ Trình 10 Giai Đoạn (10-Phase Roadmap)

### Phase 1: Nền Tảng & Môi Trường (Foundation)
- Cấu hình PostgreSQL, Redis, Docker Compose.
- Khởi tạo repo `backend` (Laravel 11) và `frontend` (Next.js 14/15 App Router).
- Cấu hình kết nối DB và cấu trúc thư mục migrations riêng biệt (`database/migrations` và `database/tenant/migrations`).

### Phase 2: Multi-Tenancy Core (Mục Tiêu Quan Trọng Nhất)
- Tạo bảng `tenants`, `domains`.
- Xây dựng `TenantContext` singleton service.
- Xây dựng `TenantManager` (hỗ trợ create schema, drop schema, switch search_path).
- Xây dựng `TenantProvisioner` (tạo schema + chạy tenant migrations).
- Xây dựng middleware `IdentifyTenant` (resolve tenant từ hostname -> set search_path).
- **Tiêu chí nghiệm thu**: `curl -H "Host: a.localhost"` và `curl -H "Host: b.localhost"` đọc ghi vào 2 schema tách biệt (`tenant_a`, `tenant_b`).

### Phase 3: Authentication & Authorization (Phân Quyền)
- Đăng ký tài khoản platform (`public.users`).
- Tạo Store mới -> Provision schema -> gán `user_tenants` role `owner`.
- JWT / Sanctum authentication hỗ trợ switch tenant context.
- Middleware kiểm tra role/permission của user trên từng tenant.

### Phase 4: Quản Lý Cửa Hàng (Store Management)
- API cập nhật thông tin cửa hàng: tên, logo, timezone, currency, tax settings.
- Quản lý custom domain & subdomain routing.

### Phase 5: Quản Lý Sản Phẩm (Catalog Engine)
- Migration tenant: `categories`, `products`, `product_variants`, `attributes`, `attribute_values`.
- CRUD Category (hỗ trợ nested/tree).
- CRUD Product + Multiple Variants (SKU, barcode, option values).
- Quản lý kho hàng (`inventories`) và cảnh báo hết hàng.

### Phase 6: E-Commerce Flow (Giỏ Hàng & Đơn Hàng)
- Migration tenant: `customers`, `carts`, `cart_items`, `orders`, `order_items`.
- Quản lý giỏ hàng (guest session + logged-in customer).
- Checkout flow: tính thuế, áp voucher/discount, validate tồn kho.
- Tạo đơn hàng và quản lý trạng thái (`pending`, `processing`, `completed`, `cancelled`).

### Phase 7: Hạ Tầng Bổ Trợ (Redis & Queue)
- Tenant-aware Cache Helper / Trait.
- Tenant-aware Queue Jobs (gửi email hóa đơn, trừ kho ngầm, đồng bộ dữ liệu).
- File upload storage tách biệt theo tenant (`storage/tenants/{tenant_id}/...`).

### Phase 8: Giao Diện Frontend (Next.js)
- Multi-domain routing qua Next.js Middleware:
  - `admin.shop1.com` -> Admin Portal.
  - `shop1.com` -> Storefront Bán Hàng.
- Next.js Server Components kết nối Backend API truyền Host header.
- Admin Dashboard: Quản lý sản phẩm, đơn hàng, khách hàng, thống kê.
- Storefront: Danh mục, trang chi tiết sản phẩm, giỏ hàng, trang thanh toán.

### Phase 9: Bảo Mật & Tối Ưu (Security & Isolation)
- Test kiểm thử chống rò rỉ dữ liệu giữa các schema (Cross-tenant leakage test).
- Validate định dạng schema name chống SQL Injection khi `CREATE SCHEMA` / `SET search_path`.
- Rate limiting theo từng tenant (tránh 1 tenant làm sập toàn server).
- CORS & CSP theo whitelist domain tenant.

### Phase 10: Kiểm Thử & Triển Khai (Testing & Deployment)
- Feature Tests: Multi-tenant request isolation, switch tenant flow.
- CI/CD pipeline với GitHub Actions.
- Docker hóa production (PHP-FPM, Nginx, PostgreSQL, Redis, Next.js).
