# DATN - E-Commerce Multi-Tenant Platform (Laravel Backend)

Hệ thống Backend xây dựng theo kiến trúc **Multi-Tenant SaaS + Modular Monolith + Layered Service + PostgreSQL Schema-per-Tenant + Event-Driven**.

---

## 1. Sơ Đồ Kiến Trúc Tổng Thể (System Architecture)

```
                    ┌─────────────────────────┐
                    │        Frontend         │
                    │     Next.js / React     │
                    └────────────┬────────────┘
                                 │ REST API (với Host header)
                                 ▼
┌─────────────────────────────────────────────────────────────┐
│                      Laravel Backend                        │
│                                                             │
│  ┌───────────────────────────────────────────────────────┐  │
│  │              Modular Monolith Core                    │  │
│  │                                                       │  │
│  │  Tenant       Catalog       Order       Payment       │  │
│  │  Module       Module        Module      Module        │  │
│  │                                                       │  │
│  │  Customer     Cart          Inventory   Notification  │  │
│  │  Module       Module        Module      Module        │  │
│  └───────────────────────────────────────────────────────┘  │
│                         │                                   │
│                 Tenant Resolution                           │
│                         │                                   │
│              ┌──────────┴──────────┐                        │
│              ▼                     ▼                        │
│       Tenant Context          Auth / RBAC                   │
└──────────────┬───────────────────────┬──────────────────────┘
               │                       │
               ▼                       ▼
        ┌─────────────┐         ┌─────────────┐
        │ PostgreSQL  │         │    Redis    │
        │             │         │             │
        │ Schema A    │         │ Cache/Queue │
        │ Schema B    │         │ Session     │
        │ Schema C    │         └─────────────┘
        └─────────────┘
```

---

## 2. Các Trụ Cột Kiến Trúc (Architecture Pillars)

1. **Modular Monolith**:
   - Mã nguồn được đóng gói theo từng miền nghiệp vụ (Domain Module) trong `app/Modules/`.
   - Các module giao tiếp qua Service Contracts hoặc Event-Driven bất đồng bộ.
2. **Schema-per-Tenant Data Isolation**:
   - `public` schema: Quản trị trung tâm (`tenants`, `domains`, `users`, `user_tenants`).
   - `tenant_*` schemas: Dữ liệu kinh doanh riêng biệt của từng cửa hàng (`categories`, `products`, `orders`, `carts`,...).
3. **Tenant Resolution & Context**:
   - `IdentifyTenant` Middleware: Đọc hostname từ Request -> tra cứu `domains` -> thiết lập `TenantContext` -> chuyển đổi `SET search_path TO "tenant_x", public`.
4. **Event-Driven Architecture**:
   - Áp dụng cho các tác vụ phi đồng bộ: `TenantCreated` (tạo schema + migrate ngầm), `OrderPlaced` (gửi mail + audit log).
5. **Tenant-Aware Cache & Queue**:
   - Cache key luôn gắn prefix theo tenant (`tenant:{id}:key`).
   - Queue jobs tự động mang theo và khôi phục ngữ cảnh tenant (`TenantAwareJob`).

---

## 3. Cấu Trúc Thư Mục (Directory Structure)

```
app/
├── Modules/
│   ├── Tenant/          # Tenants, Domains, UserTenants, Provisioning
│   ├── Catalog/         # Categories, Products, Variants, Attributes
│   ├── Inventory/       # Stock tracking, Warehouses, Reservations
│   ├── Cart/            # Guest & Customer Carts, Cart Items
│   ├── Order/           # Orders, Order Items, Status Transitions
│   ├── Customer/        # Store Customers, Addresses
│   ├── Payment/         # Payment Gateways, Transactions, Webhooks
│   └── Notification/   # Email, SMS, In-app Notifications
├── Core/
│   ├── Context/         # TenantContext Singleton
│   ├── Middleware/      # IdentifyTenant Middleware
│   ├── Database/        # SchemaManager, TenantMigrator
│   └── Jobs/            # TenantAwareJob base class
config/
database/
├── migrations/          # Migrations cho public schema
└── tenant/migrations/   # Migrations riêng cho từng tenant schema
```

---

## 4. Lộ Trình Phát Triển Ngắn Hạn (Short-Term Roadmap)

- [x] **Phase 1: Foundation**: Cấu hình Laravel 11, PostgreSQL (Aiven Cloud), Redis/Valkey (`predis`), Next.js repo.
- [x] **Phase 2: Multi-Tenancy Core (Tenant Module)**:
  - [x] Multi-tenancy resolution & isolated database/schema execution.
  - [x] Tenant migration pipeline.
- [x] **Phase 3: Central Auth & RBAC**:
  - [x] Đăng ký/đăng nhập Platform Users (`public.users`) & Sanctum multi-tenant tokens.
  - [x] Liên kết User - Store với phân quyền Role (`user_tenants` - owner, admin, staff).
  - [x] Middleware `CheckTenantRole` bảo vệ API admin cửa hàng.
  - [x] Feature test hoàn chỉnh cho Auth & RBAC isolation.
- [x] **Phase 4: Catalog & Product Module**:
  - [x] Migration `categories`, `products`, `product_variants`, `attributes`, `attribute_values`, `variant_attribute_values`, `product_attribute_values` (EAV Pattern).
  - [x] Eloquent Models & quan hệ biến thể đa ngành hàng.
  - [x] Tenant seeder & Feature test cô lập dữ liệu catalog.
