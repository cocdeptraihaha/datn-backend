# Lộ Trình Phát Triển: E-Commerce Multi-Tenant Platform

## 1. Kiến Trúc Hệ Thống (System Architecture)

```
                    ┌─────────────────────────┐
                    │    Next.js Frontend     │
                    │ (admin.shop.com / shop) │
                    └────────────┬────────────┘
                                 │ REST API (Host header)
                                 ▼
┌─────────────────────────────────────────────────────────────┐
│                    Laravel Modular Monolith                 │
│                                                             │
│   Modules:                                                  │
│   ├── Tenant (Stores, Domains, Provisioning, UserTenants)   │
│   ├── Catalog (Categories, Products, Variants, Attributes)  │
│   ├── Inventory (Stocks, Stock Movements, Warehouses)       │
│   ├── Cart (Session Cart, Customer Cart)                    │
│   ├── Order (Orders, Order Items, Fulfillment)              │
│   ├── Customer (Store Customers, Profiles)                  │
│   ├── Payment (Payment Gateways, Transactions)              │
│   └── Notification (Mail, Notifications)                    │
│                                                             │
│   Resolution:                                               │
│   IdentifyTenant MW ──► TenantContext ──► SET search_path   │
└──────────────┬───────────────────────────────┬──────────────┘
               │                               │
               ▼                               ▼
       PostgreSQL (Aiven)               Redis/Valkey (Aiven)
       ├── public (Central)             ├── Tenant-Aware Cache
       └── tenant_* (Per Store)         ├── Queue Jobs & Workers
                                        └── Session Store
```

---

## 2. Thiết Kế Cơ Sở Dữ Liệu (Database Design)

### 2.1 Schema `public` (Platform Control Plane)

- **`tenants`**: `id`, `name`, `slug`, `schema_name`, `status`, `timestamps`
- **`domains`**: `id`, `tenant_id`, `domain`, `type` (`subdomain`, `custom`), `is_primary`, `timestamps`
- **`users`**: `id`, `name`, `email`, `password`, `timestamps`
- **`user_tenants`**: `id`, `user_id`, `tenant_id`, `role` (`owner`, `admin`, `staff`), `timestamps`

### 2.2 Schema `tenant_*` (Store Business Data Plane)

- **`categories`**: `id`, `name`, `slug`, `parent_id`, `timestamps`
- **`products`**: `id`, `name`, `slug`, `description`, `price`, `status`, `timestamps`
- **`product_variants`**: `id`, `product_id`, `sku`, `price`, `timestamps`
- **`attributes`**: `id`, `name`, `timestamps`
- **`attribute_values`**: `id`, `attribute_id`, `value`
- **`variant_attribute_values`**: `variant_id`, `attribute_value_id`
- **`inventories`**: `id`, `variant_id`, `quantity`, `reserved_quantity`, `timestamps`
- **`customers`**: `id`, `name`, `email`, `phone`, `password`, `timestamps`
- **`carts`**: `id`, `customer_id` (nullable), `session_id`, `timestamps`
- **`cart_items`**: `id`, `cart_id`, `variant_id`, `quantity`, `price`
- **`orders`**: `id`, `customer_id`, `code`, `total_amount`, `status`, `payment_status`, `timestamps`
- **`order_items`**: `id`, `order_id`, `variant_id`, `quantity`, `unit_price`, `total_price`

---

## 3. Lộ Trình 10 Giai Đoạn Chi Tiết

### Phase 1: Foundation (Đã xong)
- [x] Laravel 11 + PostgreSQL (Aiven) + Redis/Valkey (Predis).
- [x] Next.js 16 (App Router) frontend repo.

### Phase 2: Multi-Tenancy Core & Tenant Module (Đã xong)
- [x] Migration `tenants`, `domains` trên schema `public` (qua `stancl/tenancy`).
- [x] Tenant resolution: middleware `InitializeTenancyByDomain` (đọc domain -> chuyển schema).
- [x] Tenant migration pipeline (`php artisan tenants:migrate`).
- [x] Feature test `TenantResolutionTest` kiểm chứng phân giải + cô lập domain.

### Phase 3: Central Auth & RBAC (Đã xong)
- [x] Platform User authentication (Sanctum tokens, model `PersonalAccessToken` dùng central connection).
- [x] API đăng ký Store mới -> tạo tenant -> gán role `owner` (`POST /api/auth/stores`).
- [x] Phân quyền Role-based qua bảng `user_tenants` + middleware `CheckTenantRole` (`tenant.role:owner,admin`).
- [x] Feature test `CentralAuthAndRbacTest` kiểm chứng Auth & RBAC isolation.

### Phase 4: Catalog & Inventory Module (Đang thực hiện)
- [x] Tenant migrations: `categories`, `products`, `product_variants`, `attributes`, `attribute_values`, `variant_attribute_values` (EAV hybrid + JSON `specs`).
- [x] Eloquent Models, quan hệ biến thể đa ngành hàng, `TenantCatalogSeeder` mẫu.
- [x] Feature test `TenantCatalogEavTest` kiểm chứng cô lập dữ liệu catalog.
- [ ] CRUD Category & nested category tree (hiện mới có GET `/api/products`).
- [ ] CRUD Product với đa biến thể (Size, Color, SKU) qua API admin.
- [ ] Module Inventory riêng (warehouses, stock movements, reservations — hiện mới có cột `stock_quantity`).

### Phase 5: Cart, Checkout & Order Module
- [ ] Tenant migrations: `customers`, `carts`, `cart_items`, `orders`, `order_items`.
- [ ] Guest & Logged-in Cart logic.
- [ ] Checkout flow: Khóa tồn kho (`lockForUpdate`), tính tiền, tạo đơn hàng.
- [ ] Event `OrderPlaced` -> gửi email hóa đơn bất đồng bộ.

### Phase 6: Payment Module & Webhooks
- [ ] Tích hợp cổng thanh toán (VNPAY / MoMo / Stripe).
- [ ] Xử lý IPN / Webhook an toàn từ cổng thanh toán.

### Phase 7: Tenant-Aware Redis Cache & Queue
- [ ] Helper tự động gắn prefix `tenant:{id}:` cho Redis.
- [ ] Trait `TenantAwareJob` cho các job chạy ngầm trong queue.

### Phase 8: Frontend (Next.js) Integration
- [ ] Middleware phân giải Subdomain (`abc.localhost` -> Storefront, `admin.abc.localhost` -> Admin).
- [ ] Axios Interceptor tự động gắn `Host` header.
- [ ] Merchant Admin Dashboard.
- [ ] Customer Storefront.

### Phase 9: Security & Data Isolation Testing
- [ ] Viết test chống rò rỉ dữ liệu chéo schema (Cross-tenant leakage tests).
- [ ] Validate triệt để schema name chống SQL Injection.
- [ ] Rate limiting per tenant.

### Phase 10: Final Deployment & Defense Prep
- [ ] Docker Compose chạy toàn bộ hệ thống.
- [ ] Chuẩn bị báo cáo ĐATN & kịch bản demo hội đồng.
