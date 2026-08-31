# Hướng Dẫn Đọc Hiểu Mã Nguồn Đồ Án E-Commerce Multi-Tenant

Tài liệu hướng dẫn lộ trình đọc code từng bước, nắm vững kiến trúc kỹ thuật và chuẩn bị trả lời phản biện hội đồng đồ án tốt nghiệp.

---

## 1. Bản Đồ Kiến Trúc Tổng Quan (Mental Model)

Hệ thống được thiết kế theo mô hình **Multi-Tenant Database Isolation** (mỗi store có database/schema dữ liệu riêng biệt để cô lập tuyệt đối dữ liệu):

```
                        Request: shop1.localhost / api/products
                                           │
                                           ▼
┌─────────────────────────────────────────────────────────────────────────────────┐
│                           TENANCY RESOLUTION LAYER                              │
│  1. Đọc Host Header (subdomain/domain)                                          │
│  2. Tra cứu Tenant trong DB Central (`tenants`, `domains`)                      │
│  3. Switch DB Connection / Schema sang tenant tương ứng                         │
└──────────────────────────────────────┬──────────────────────────────────────────┘
                                       │
                    ┌──────────────────┴──────────────────┐
                    ▼                                     ▼
      [ CENTRAL DATA PLANE ]                    [ TENANT DATA PLANE ]
      - DB: `database.sqlite` / `public`        - DB: `tenant{id}` / `tenant_*`
      - Quản lý User hệ thống                  - Sản phẩm (Product, Variants)
      - Danh sách Store (Tenants)               - Danh mục (Category)
      - Phân quyền Store (UserTenant)           - Thuộc tính EAV (Attributes)
      - Token đăng nhập (Sanctum)               - Đơn hàng, Giỏ hàng, Tồn kho
```

---

## 2. Lộ Trình 5 Bước Đọc Hiểu Code (Code Reading Workflow)

### Bước 1: Khởi động Multi-Tenancy Engine (Core Tenancy)
Đọc cách hệ thống nhận diện và nạp tenant:
1. `backend/config/tenancy.php`: Cấu hình driver database, middleware pipeline, tiền tố cơ sở dữ liệu.
2. `backend/app/Providers/TenancyServiceProvider.php`: Khai báo event hooks (tự động tạo DB khi tạo tenant, xóa DB khi xóa tenant).
3. `backend/app/Models/Tenant.php`: Model đại diện store, cấu hình các trường tự sinh (`id`, `tenancy_db_name`).

### Bước 2: Thiết kế Cơ sở dữ liệu (Central vs Tenant Migrations)
Hiểu rõ bảng nào nằm ở tầng trung tâm, bảng nào nằm ở tầng tenant:
1. **Central Schema (Dùng chung toàn hệ thống):**
   - `backend/database/migrations/2019_09_15_000010_create_tenants_table.php`: Bảng `tenants`.
   - `backend/database/migrations/2019_09_15_000020_create_domains_table.php`: Bảng mapping domain -> tenant.
   - `backend/database/migrations/0001_01_01_000000_create_users_table.php`: Tài khoản người dùng chung.
   - `backend/database/migrations/2026_08_28_130000_create_user_tenants_table.php`: Bảng phân quyền 1 user có nhiều role ở nhiều store (`owner`, `admin`, `staff`).
2. **Tenant Schema (Cô lập cho từng store):**
   - `backend/database/migrations/tenant/2026_01_01_000001_create_catalog_tables.php`: Hệ thống bảng Catalog & EAV (`categories`, `products`, `product_variants`, `attributes`, `attribute_values`, `variant_attribute_values`, `inventories`).

### Bước 3: Luồng Request & Phân luồng API (Routing & Middleware)
Xem cách phân tách ranh giới giữa Central API và Storefront API:
1. **Central Routes (`backend/routes/api.php`):**
   - Đăng ký tài khoản (`POST /api/auth/register`).
   - Đăng nhập (`POST /api/auth/login`).
   - Tạo store mới (`POST /api/auth/stores`) -> Tự kích hoạt event tạo tenant DB.
2. **Tenant Routes (`backend/routes/tenant.php`):**
   - Chứa middleware `InitializeTenancyByDomain` và `PreventAccessFromCentralDomains`.
   - Lấy thông tin store (`GET /api/tenant-info`).
   - Lấy danh sách sản phẩm theo store (`GET /api/products`).
   - Admin store (`GET /api/admin/dashboard`) -> Được bảo vệ bởi middleware `tenant.role:owner,admin`.

### Bước 4: Nghiệp vụ & Data Model EAV (Catalog & Variants)
Xem cách xử lý sản phẩm có nhiều biến thể (Size, Màu sắc, SKU):
1. `backend/app/Models/Product.php`: Quan hệ `hasMany(ProductVariant::class)`.
2. `backend/app/Models/ProductVariant.php`: Mỗi SKU có giá, tồn kho (`hasOne(Inventory::class)`), liên kết giá trị thuộc tính qua `VariantAttributeValue`.
3. `backend/app/Models/Attribute.php` & `backend/app/Models/AttributeValue.php`: Lưu động các loại thuộc tính (Màu, Size, Dung lượng).
4. `backend/database/seeders/TenantCatalogSeeder.php`: Code mẫu tạo quan hệ cha - con - biến thể.

### Bước 5: Đọc Test Cases (Cách nhanh nhất để nắm trọn hành vi hệ thống)
Mỗi file test mô tả một kịch bản sử dụng thực tế từ A - Z:
1. `backend/tests/Feature/TenantResolutionTest.php`:
   - Test resolve đúng DB khi gọi qua domain `tenant1.localhost` vs `tenant2.localhost`.
   - Test chặn request không có tenant hợp lệ (`404 Tenant not found`).
2. `backend/tests/Feature/CentralAuthAndRbacTest.php`:
   - Test đăng ký -> tạo store tự động -> cấp quyền `owner`.
   - Test User A không có quyền vào trang admin của Store B (`403 Forbidden`).
3. `backend/tests/Feature/TenantCatalogEavTest.php`:
   - Test truy vấn sản phẩm kèm toàn bộ biến thể và thuộc tính EAV.
   - Test cô lập dữ liệu: Store A thêm sản phẩm, Store B hoàn toàn không thấy.

---

## 3. Các Câu Hỏi Trọng Tâm Thường Gặp Khi Bảo Vệ ĐATN

| Câu hỏi | Điểm mấu chốt để trả lời | File code dẫn chứng |
|---------|--------------------------|---------------------|
| **1. Multi-tenant trong đồ án chạy theo kiến trúc nào?** | Database-per-tenant (hoặc Schema-per-tenant trên PostgreSQL). Mỗi store có vùng dữ liệu riêng, chung mã nguồn backend/frontend. | `backend/config/tenancy.php` |
| **2. Làm sao hệ thống biết request gửi đến thuộc về store nào?** | Middleware đọc header `Host`, đối soát bảng `domains` ở DB Central, nạp context và chuyển kết nối DB tương ứng. | `backend/routes/tenant.php`, `backend/tests/Feature/TenantResolutionTest.php` |
| **3. Một user quản lý nhiều store như thế nào?** | Quản lý qua bảng trung gian `user_tenants` (User ID - Tenant ID - Role). Kiểm tra qua middleware `CheckTenantRole`. | `backend/app/Http/Middleware/CheckTenantRole.php` |
| **4. Tại sao chọn mô hình EAV cho Catalog?** | Cho phép mỗi ngành hàng (thời trang, điện tử, đồ gia dụng) tự định nghĩa thuộc tính tùy ý mà không cần sửa cấu trúc bảng DB. | `backend/database/migrations/tenant/2026_01_01_000001_create_catalog_tables.php` |
| **5. Làm thế nào để đảm bảo không bị rò rỉ dữ liệu giữa các tenant?** | Sử dụng kết nối DB riêng biệt + Middleware `PreventAccessFromCentralDomains`. Đã được kiểm chứng qua tự động hóa test case. | `backend/tests/Feature/TenantCatalogEavTest.php` |

---

## 4. Lệnh Kiểm Chứng & Chạy Thử Nhanh

Mở terminal tại thư mục `backend/`:

```bash
# 1. Chạy toàn bộ test suites để kiểm tra tính toàn vẹn
php artisan test

# 2. Chạy riêng test phân giải tenant
php artisan test --filter=TenantResolutionTest

# 3. Chạy riêng test phân quyền RBAC
php artisan test --filter=CentralAuthAndRbacTest

# 4. Chạy riêng test sản phẩm & biến thể EAV
php artisan test --filter=TenantCatalogEavTest
```
