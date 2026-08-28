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

### Phase 2: Multi-Tenancy Core & Tenant Module
- [ ] Migration `tenants`, `domains` trên schema `public`.
- [ ] Core Services: `TenantContext` (Singleton), `TenantManager` (Schema switcher).
- [ ] Core Middleware: `IdentifyTenant` (Đọc domain -> SET `search_path`).
- [ ] `TenantProvisioner` & Event `TenantCreated`: Tự động tạo schema + chạy tenant migrations.
- [ ] Command `php artisan tenant:migrate` chạy migration cho toàn bộ hoặc từng tenant.

### Phase 3: Central Auth & RBAC
- [ ] Platform User authentication (Sanctum / JWT).
- [ ] API đăng ký Store mới -> kích hoạt provisioning -> gán role `owner`.
- [ ] Phân quyền Role-based: Middleware kiểm tra quyền truy cập theo từng store.

### Phase 4: Catalog & Inventory Module
- [ ] Tenant migrations: `categories`, `products`, `product_variants`, `attributes`, `inventories`.
- [ ] CRUD Category & nested category tree.
- [ ] CRUD Product với đa biến thể (Size, Color, SKU).
- [ ] Quản lý tồn kho cơ bản.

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
