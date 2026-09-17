# Lộ Trình Phát Triển: E-Commerce Multi-Tenant Platform (Mô Hình MVC)

## 1. Kiến Trúc Hệ Thống MVC

```
                                  [ VIEW LAYER ]
   ┌─────────────────────────────────────┬─────────────────────────────────────┐
   │         Next.js Frontend            │       Laravel Blade Views           │
   │  - Storefront: Khách hàng mua sắm   │  - Super Admin Dashboard (Central)  │
   │  - Tenant Admin: Chủ cửa hàng (SaaS)│  - Quản trị toàn bộ tenant & system │
   └──────────────────┬──────────────────┴──────────────────┬──────────────────┘
                      │ REST API                            │ Server-Side Render
                      ▼                                     ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│                            [ CONTROLLER LAYER ]                              │
│                      (Laravel Controllers & Middleware)                      │
│                                                                              │
│   ├── Central: AuthController, SuperAdminController                          │
│   ├── Tenant: ProductController, CategoryController, OrderController,...     │
│   └── Middleware: IdentifyTenant -> TenantContext -> Schema Switch           │
└──────────────────────────────────────┬───────────────────────────────────────┘
                                       │
                                       ▼
┌──────────────────────────────────────────────────────────────────────────────┐
│                              [ MODEL LAYER ]                                 │
│                                                                              │
│       PostgreSQL (Aiven)                      Redis/Valkey (Aiven)           │
│       ├── public (Central Models)             ├── Tenant-Aware Cache         │
│       │   (tenants, domains, users)           ├── Queue Jobs & Workers       │
│       └── tenant_* (Tenant Models)            └── Session Store              │
│           (categories, products, orders)                                     │
└──────────────────────────────────────────────────────────────────────────────┘
```

---

## 2. Thiết Kế Tầng Model & Database

### 2.1 Central Models (Schema `public` - Nền tảng quản trị)

- **`Tenant` (`tenants`)**: `id`, `name`, `slug`, `schema_name`, `status`, `timestamps`
- **`Domain` (`domains`)**: `id`, `tenant_id`, `domain`, `type` (`subdomain`, `custom`), `is_primary`, `timestamps`
- **`User` (`users`)**: `id`, `name`, `email`, `password`, `timestamps`
- **`UserTenant` (`user_tenants`)**: `id`, `user_id`, `tenant_id`, `role` (`owner`, `admin`, `staff`), `timestamps`

### 2.2 Tenant Business Models (Schema `tenant_*` - Nghiệp vụ từng cửa hàng)

- **`Category` (`categories`)**: `id`, `name`, `slug`, `parent_id`, `timestamps`
- **`Product` (`products`)**: `id`, `name`, `slug`, `description`, `price`, `status`, `timestamps`
- **`ProductVariant` (`product_variants`)**: `id`, `product_id`, `sku`, `price`, `timestamps`
- **`Attribute` (`attributes`)**: `id`, `name`, `timestamps`
- **`AttributeValue` (`attribute_values`)**: `id`, `attribute_id`, `value`
- **`VariantAttributeValue` (`variant_attribute_values`)**: `variant_id`, `attribute_value_id`
- **`Inventory` (`inventories`)**: `id`, `variant_id`, `quantity`, `reserved_quantity`, `timestamps`
- **`Customer` (`customers`)**: `id`, `name`, `email`, `phone`, `password`, `timestamps`
- **`Cart` (`carts`)**: `id`, `customer_id` (nullable), `session_id`, `timestamps`
- **`CartItem` (`cart_items`)**: `id`, `cart_id`, `variant_id`, `quantity`, `price`
- **`Order` (`orders`)**: `id`, `customer_id`, `code`, `total_amount`, `status`, `payment_status`, `timestamps`
- **`OrderItem` (`order_items`)**: `id`, `order_id`, `variant_id`, `quantity`, `unit_price`, `total_price`

---

## 3. Lộ Trình Triển Khai Theo Từng Thành Phần MVC

### Phase 1: Foundation (Đã xong)
- [x] Laravel 11 + PostgreSQL (Aiven) + Redis/Valkey (Predis).
- [x] Next.js 16 (App Router) frontend repo.

### Phase 2: Multi-Tenancy Core & Model Resolution (Đã xong)
- [x] Migration `tenants`, `domains` trên schema `public`.
- [x] Middleware Controller `InitializeTenancyByDomain` (phân giải domain -> nạp tenant context).
- [x] Tenant migration pipeline (`php artisan tenants:migrate`).
- [x] Feature test `TenantResolutionTest` kiểm chứng phân giải + cô lập schema.

### Phase 3: Central Auth & RBAC (Controller + Model) (Đã xong)
- [x] Platform User Model & Sanctum Token Authentication.
- [x] `AuthController`: Đăng ký, đăng nhập, tạo store mới (`POST /api/auth/stores`).
- [x] RBAC qua Model `UserTenant` + Middleware `CheckTenantRole` (`tenant.role:owner,admin`).
- [x] Feature test `CentralAuthAndRbacTest` kiểm chứng Auth & RBAC isolation.

### Phase 4: Tenant Catalog & EAV Models (Đã xong)
- [x] Tenant migrations & Models: `Category`, `Product`, `ProductVariant`, `Attribute`, `AttributeValue`, `VariantAttributeValue`, `Media`, `ProductImage`.
- [x] `TenantCatalogSeeder` mẫu dữ liệu đa ngành hàng.
- [x] Feature test `TenantCatalogEavTest` kiểm chứng cô lập dữ liệu catalog.
- [x] CRUD Category Controller & nested tree (`TenantCategoryController`).
- [x] CRUD Attribute & Values Controller (`TenantAttributeController`).
- [x] CRUD Product Controller với đa biến thể (Size, Color, SKU) cho Merchant Admin (`TenantAdminProductController`).
- [x] Media upload & Product image assignment (`TenantMediaController`).
- [x] Feature tests `TenantCatalogCrudTest` & `TenantMediaTest` kiểm chứng phân quyền và CRUD.

### Phase 5: Super Admin View (Laravel Blade)
- [ ] Controller `SuperAdminController` phục vụ giao diện quản trị trung tâm.
- [ ] Blade Views: Dashboard tổng quan, danh sách & trạng thái tenants, thống kê hệ thống.
- [ ] Quản lý domain & tenant provisioning trực tiếp trên web Blade.

### Phase 6: Cart, Checkout & Order Flow (Controller + Model)
- [ ] Models & Migrations: `Customer`, `Cart`, `CartItem`, `Order`, `OrderItem`.
- [ ] Cart Controller: Guest cart & Customer cart.
- [ ] Checkout Controller: Lock tồn kho, tính toán giá, xuất đơn hàng.
- [ ] Event-driven: `OrderPlaced` event gửi email thông báo.

### Phase 7: Payment Module & Webhooks
- [ ] Controller xử lý tích hợp cổng thanh toán (VNPAY / MoMo / Stripe).
- [ ] IPN / Webhook endpoint xác thực giao dịch an toàn.

### Phase 8: Next.js Views (Storefront & Tenant Admin)
- [ ] Next.js Middleware nhận diện Subdomain (`abc.localhost` -> Storefront, `admin.abc.localhost` -> Tenant Admin).
- [ ] Tenant Merchant Admin View: Quản lý sản phẩm, đơn hàng, cấu hình shop.
- [ ] Tenant Storefront View: Duyệt sản phẩm, giỏ hàng, đặt hàng thanh toán.

### Phase 9: Testing & Security Isolation
- [ ] Test chống rò rỉ dữ liệu chéo giữa các View và Schema.
- [ ] Rate limiting per tenant trên Controller.

### Phase 10: Final Deployment & Defense Prep
- [ ] Docker Compose chạy toàn bộ ứng dụng (Next.js + Laravel + DB).
- [ ] Báo cáo đồ án tốt nghiệp theo cấu trúc kiến trúc MVC.
