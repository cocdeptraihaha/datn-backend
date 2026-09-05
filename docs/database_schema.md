# THIẾT KẾ DATABASE MULTI-TENANT PRODUCTION (SHOPIFY-LIKE & VIETNAM-FIRST)

> **Tech Stack:** Laravel 13, PHP 8.3, `stancl/tenancy` v3.10, Redis, MySQL 8.0+ / PostgreSQL 15+.  
> **Kiến trúc:** Database-per-Tenant (Central DB quản lý nền tảng SaaS & App Ecosystem + Tenant DB riêng cho từng Merchant).

---

# PHẦN I: CENTRAL DATABASE (SAAS PLATFORM & APP ECOSYSTEM)

### 1. `tenants` (Quản lý Merchant Shop)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | VARCHAR(64) | PK | | Slug định danh shop (vd: `coolmate`, `shop-fashion`) |
| `name` | VARCHAR(255) | NOT NULL | | Tên hiển thị của shop |
| `plan_id` | BIGINT UNSIGNED | FK -> `plans(id)` | NULL | Gói cước SaaS đang sử dụng |
| `status` | ENUM | 'trial','active','suspended','expired' | 'trial' | Trạng thái gian hàng |
| `db_name` | VARCHAR(128) | NULL | NULL | Tên database tenant vật lý |
| `currency` | VARCHAR(10) | NOT NULL | 'VND' | Tiền tệ mặc định |
| `timezone` | VARCHAR(50) | NOT NULL | 'Asia/Ho_Chi_Minh' | Múi giờ merchant |
| `data` | JSON | NULL | NULL | Metadata cấu hình riêng cho stancl/tenancy |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP | NULL | NULL | Thời gian cập nhật |

### 2. `domains` (Tên miền & Subdomain)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `domain` | VARCHAR(255) | UNIQUE, NOT NULL | | Domain (vd: `myshop.vn`, `store.saas.com`) |
| `tenant_id` | VARCHAR(64) | FK -> `tenants(id)` ON DELETE CASCADE | | ID shop sở hữu |
| `is_primary` | BOOLEAN | NOT NULL | TRUE | Domain chính thức của shop |
| `is_fallback`| BOOLEAN | NOT NULL | FALSE | Subdomain mặc định do platform cấp |
| `ssl_status` | ENUM | 'pending','active','failed' | 'pending' | Trạng thái chứng chỉ SSL Let's Encrypt |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP | NULL | NULL | Thời gian cập nhật |

### 3. `users` (Tài khoản Central / Merchant Owner)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `name` | VARCHAR(255) | NOT NULL | | Họ tên chủ shop / admin hệ thống |
| `email` | VARCHAR(255) | UNIQUE, NOT NULL | | Email đăng nhập |
| `password` | VARCHAR(255) | NOT NULL | | Mật khẩu hash |
| `phone` | VARCHAR(32) | NULL | NULL | Số điện thoại |
| `is_super_admin` | BOOLEAN | NOT NULL | FALSE | Quản trị viên cấp cao nhất platform |
| `email_verified_at` | TIMESTAMP | NULL | NULL | Xác thực email |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP | NULL | NULL | Thời gian cập nhật |

### 4. `user_tenants` (Mapping User - Tenant & Phân quyền)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `user_id` | BIGINT UNSIGNED | FK -> `users(id)` ON DELETE CASCADE | | ID người dùng |
| `tenant_id` | VARCHAR(64) | FK -> `tenants(id)` ON DELETE CASCADE | | ID shop |
| `role` | ENUM | 'owner','admin','staff' | 'owner' | Quyền quản lý merchant |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian gán quyền |
| *Ràng buộc* | UNIQUE KEY (`user_id`, `tenant_id`) | | | 1 user không gán trùng 1 tenant |

### 5. `plans` (Gói cước SaaS)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `name` | VARCHAR(100) | NOT NULL | | Tên gói (Free, Starter, Growth, Enterprise) |
| `slug` | VARCHAR(100) | UNIQUE, NOT NULL | | Mã gói cước |
| `price` | DECIMAL(14,2) | NOT NULL | 0.00 | Giá cước |
| `interval` | ENUM | 'month','year' | 'month' | Chu kỳ thu phí |
| `limits` | JSON | NOT NULL | | Giới hạn: `{"max_products":1000,"max_locations":3,"max_staff":5}` |
| `features` | JSON | NULL | NULL | Tính năng mở khóa: `["api_access","custom_domain","metafields"]` |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Tắt gói |

### 6. `subscriptions` (Thuê bao dịch vụ & Thanh toán SaaS)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `tenant_id` | VARCHAR(64) | FK -> `tenants(id)` ON DELETE CASCADE | | ID shop |
| `plan_id` | BIGINT UNSIGNED | FK -> `plans(id)` | | ID gói cước |
| `status` | ENUM | 'trialing','active','past_due','cancelled' | 'trialing' | Trạng thái gói |
| `starts_at` | TIMESTAMP | NOT NULL | | Bắt đầu chu kỳ |
| `ends_at` | TIMESTAMP | NULL | NULL | Hết hạn chu kỳ |
| `trial_ends_at` | TIMESTAMP | NULL | NULL | Hết hạn dùng thử |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo |

### 7. `apps` (Hệ sinh thái App Platform - 3rd Party Extensions)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID app |
| `name` | VARCHAR(255) | NOT NULL | | Tên ứng dụng (vd: Zalo Marketing, KiotViet Sync) |
| `slug` | VARCHAR(100) | UNIQUE, NOT NULL | | Slug ứng dụng |
| `client_id` | VARCHAR(64) | UNIQUE, NOT NULL | | OAuth Client ID |
| `client_secret` | VARCHAR(128)| NOT NULL | | OAuth Client Secret |
| `redirect_uri`| VARCHAR(500) | NOT NULL | | Callback URL sau xác thực |
| `webhook_url` | VARCHAR(500) | NULL | NULL | URL nhận event từ core |
| `scopes` | JSON | NOT NULL | | Quyền app yêu cầu: `["read_products","write_orders"]` |
| `is_published`| BOOLEAN | NOT NULL | FALSE | Đã duyệt lên App Store |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo |

### 8. `app_installations` (App đã cài đặt vào từng Shop)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `app_id` | BIGINT UNSIGNED | FK -> `apps(id)` ON DELETE CASCADE | | ID App |
| `tenant_id` | VARCHAR(64) | FK -> `tenants(id)` ON DELETE CASCADE | | ID Shop |
| `access_token` | VARCHAR(255)| NOT NULL | | Token API cấp riêng cho shop |
| `settings` | JSON | NULL | NULL | Cấu hình riêng của app trong shop |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Trạng thái hoạt động |
| `installed_at` | TIMESTAMP | NOT NULL | CURRENT_TIMESTAMP | Thời gian cài |
| *Ràng buộc* | UNIQUE KEY (`app_id`, `tenant_id`) | | | 1 shop chỉ cài 1 instance app |

### 9. `webhooks` (Đăng ký Webhook lắng nghe sự kiện)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `tenant_id` | VARCHAR(64) | FK -> `tenants(id)` ON DELETE CASCADE | | ID Shop |
| `app_id` | BIGINT UNSIGNED | FK -> `apps(id)` ON DELETE CASCADE | NULL | App tạo webhook (NULL nếu shop tự tạo) |
| `topic` | VARCHAR(100) | NOT NULL | | Tên event (`order.created`, `inventory.updated`) |
| `endpoint_url` | VARCHAR(500) | NOT NULL | | URL nhận webhook |
| `secret` | VARCHAR(128) | NOT NULL | | Khóa ký HMAC SHA-256 xác thực |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Tắt |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo |

### 10. `webhook_deliveries` (Nhật ký bắn Webhook & Retry)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `webhook_id` | BIGINT UNSIGNED | FK -> `webhooks(id)` ON DELETE CASCADE | | ID Webhook |
| `event_id` | VARCHAR(64) | NOT NULL | | ID duy nhất của sự kiện (Idempotency) |
| `payload` | JSON | NOT NULL | | Nội dung JSON gửi đi |
| `attempt_count` | TINYINT UNSIGNED | NOT NULL | 1 | Số lần đã retry |
| `response_status` | INT | NULL | NULL | HTTP Status Code nhận về (200, 500,...) |
| `response_body` | TEXT | NULL | NULL | Phản hồi từ server nhận |
| `next_retry_at` | TIMESTAMP | NULL | NULL | Thời điểm retry kế tiếp |
| `delivered_at` | TIMESTAMP | NULL | NULL | Thời điểm gửi thành công |
| `created_at` | TIMESTAMP | NOT NULL | CURRENT_TIMESTAMP | Thời gian bắn event |

---

# PHẦN II: TENANT DATABASE (DỮ LIỆU NỘI BỘ TỪNG SHOP)

---

## 1. MEDIA, METAFIELDS & CATALOG (SẢN PHẨM & MỞ RỘNG)

#### `media` (Quản lý File & Ảnh tập trung)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `disk` | VARCHAR(50) | NOT NULL | 's3' | Driver lưu trữ (`s3`, `local`, `gcs`) |
| `path` | VARCHAR(500) | NOT NULL | | Đường dẫn file trên storage |
| `url` | VARCHAR(500) | NOT NULL | | URL truy cập public / CDN |
| `mime_type` | VARCHAR(100) | NOT NULL | | Kiểu file (`image/jpeg`, `video/mp4`) |
| `size_bytes` | BIGINT UNSIGNED | NOT NULL | 0 | Dung lượng file (tính quota storage) |
| `alt_text` | VARCHAR(255) | NULL | NULL | Văn bản thay thế chuẩn SEO |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tải lên |

#### `categories` (Danh mục sản phẩm phân cấp)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID danh mục |
| `parent_id` | BIGINT UNSIGNED | FK -> `categories(id)` ON DELETE SET NULL | NULL | Danh mục cha |
| `name` | VARCHAR(255) | NOT NULL | | Tên danh mục |
| `slug` | VARCHAR(255) | UNIQUE, NOT NULL | | Đường dẫn tĩnh |
| `image_id` | BIGINT UNSIGNED | FK -> `media(id)` ON DELETE SET NULL | NULL | Ảnh đại diện |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Trạng thái hiển thị |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP | NULL | NULL | Thời gian cập nhật |

#### `collections` (Bộ sưu tập sản phẩm - Manual & Smart)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `title` | VARCHAR(255) | NOT NULL | | Tên bộ sưu tập (vd: Summer Sale, Áo Nam Hot) |
| `slug` | VARCHAR(255) | UNIQUE, NOT NULL | | Handle URL |
| `description` | TEXT | NULL | NULL | Mô tả bộ sưu tập |
| `image_id` | BIGINT UNSIGNED | FK -> `media(id)` ON DELETE SET NULL | NULL | Ảnh cover |
| `type` | ENUM | 'manual','automated' | 'manual' | Chọn tay hoặc tự động match theo rule |
| `rules_match_type` | ENUM | 'all','any' | 'all' | Phải thỏa mãn tất cả hay chỉ cần 1 rule |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Tắt |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP | NULL | NULL | Thời gian cập nhật |

#### `collection_rules` (Rule lọc cho Automated Collections)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `collection_id` | BIGINT UNSIGNED | FK -> `collections(id)` ON DELETE CASCADE | | ID bộ sưu tập |
| `field` | VARCHAR(50) | NOT NULL | | Trường so sánh (`tag`, `price`, `vendor`, `title`) |
| `operator` | ENUM | 'equals','not_equals','greater_than','less_than','contains' | NOT NULL | Toán tử điều kiện |
| `value` | VARCHAR(255) | NOT NULL | | Giá trị điều kiện (vd: `500000`, `AO-NAM`) |

#### `collection_products` (Sản phẩm thuộc bộ sưu tập)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `collection_id` | BIGINT UNSIGNED | FK -> `collections(id)` ON DELETE CASCADE | | ID bộ sưu tập |
| `product_id` | BIGINT UNSIGNED | FK -> `products(id)` ON DELETE CASCADE | | ID sản phẩm |
| `sort_order` | INT | NOT NULL | 0 | Thứ tự sắp xếp hiển thị |
| *Ràng buộc* | UNIQUE KEY (`collection_id`, `product_id`) | | | Tránh trùng lặp sản phẩm |

#### `products` (Sản phẩm cha)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID sản phẩm |
| `category_id` | BIGINT UNSIGNED | FK -> `categories(id)` ON DELETE SET NULL | NULL | ID danh mục |
| `name` | VARCHAR(255) | NOT NULL | | Tên sản phẩm |
| `slug` | VARCHAR(255) | NOT NULL | | Đường dẫn tĩnh |
| `description` | LONGTEXT | NULL | NULL | Nội dung chi tiết |
| `brand` | VARCHAR(100) | NULL | NULL | Thương hiệu |
| `base_price` | DECIMAL(14,2)| NOT NULL | 0.00 | Giá niêm yết cơ sở |
| `tags` | JSON | NULL | NULL | Tag phân loại: `["ao-nam", "cotton", "hot"]` |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Tắt |
| `deleted_at` | TIMESTAMP | NULL | NULL | Xóa mềm (SoftDeletes) |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP | NULL | NULL | Thời gian cập nhật |

#### `attributes` & `attribute_values` (Thuộc tính & Giá trị biến thể)
```sql
-- Thuộc tính: Size, Màu, RAM...
CREATE TABLE attributes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    code VARCHAR(50) UNIQUE NOT NULL,
    type VARCHAR(30) DEFAULT 'select',
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL
);

-- Giá trị: S, M, L, Đỏ, 16GB...
CREATE TABLE attribute_values (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    attribute_id BIGINT UNSIGNED NOT NULL,
    value VARCHAR(100) NOT NULL,
    label VARCHAR(100) NULL,
    color_code VARCHAR(20) NULL,
    FOREIGN KEY (attribute_id) REFERENCES attributes(id) ON DELETE CASCADE
);
```

#### `product_variants` (Biến thể SKU bán hàng)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID biến thể |
| `product_id` | BIGINT UNSIGNED | FK -> `products(id)` ON DELETE CASCADE | | ID sản phẩm cha |
| `sku` | VARCHAR(64) | UNIQUE, NOT NULL | | Mã định danh quản lý SKU |
| `barcode` | VARCHAR(64) | NULL | NULL | Mã vạch (EAN/UPC) |
| `price` | DECIMAL(14,2)| NOT NULL | | Giá bán lẻ |
| `cost_price` | DECIMAL(14,2)| NULL | NULL | Giá vốn nhập hàng |
| `compare_at_price` | DECIMAL(14,2)| NULL | NULL | Giá gốc trước giảm giá |
| `weight_grams` | INT UNSIGNED | NOT NULL | 0 | Khối lượng (gram) để tính cước ship |
| `options_summary` | JSON | NULL | NULL | Cache nhanh: `{"size":"L","color":"Đỏ"}` |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Mở bán / Tạm dừng |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP | NULL | NULL | Thời gian cập nhật |

#### `variant_attribute_values` (Pivot Biến thể - Thuộc tính)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `variant_id` | BIGINT UNSIGNED | FK -> `product_variants(id)` ON DELETE CASCADE | | ID biến thể |
| `attribute_id` | BIGINT UNSIGNED | FK -> `attributes(id)` ON DELETE CASCADE | | ID thuộc tính |
| `attribute_value_id` | BIGINT UNSIGNED | FK -> `attribute_values(id)` ON DELETE CASCADE | | ID giá trị |
| *Ràng buộc* | UNIQUE KEY (`variant_id`, `attribute_id`) | | | 1 biến thể có 1 giá trị/thuộc tính |

#### `product_images` (Gán ảnh cho sản phẩm / biến thể màu)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `product_id` | BIGINT UNSIGNED | FK -> `products(id)` ON DELETE CASCADE | | ID sản phẩm |
| `variant_id` | BIGINT UNSIGNED | FK -> `product_variants(id)` ON DELETE SET NULL | NULL | Gán riêng cho biến thể màu |
| `media_id` | BIGINT UNSIGNED | FK -> `media(id)` ON DELETE CASCADE | | ID ảnh từ bảng `media` |
| `is_thumbnail` | BOOLEAN | NOT NULL | FALSE | Ảnh đại diện chính |
| `sort_order` | INT | NOT NULL | 0 | Thứ tự hiển thị |

#### `metafield_definitions` & `metafields` (Custom Fields mở rộng linh hoạt)
```sql
-- Định nghĩa schema metafield (vd: product.warranty, customer.tax_code)
CREATE TABLE metafield_definitions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    namespace VARCHAR(50) NOT NULL, -- "custom", "vietnam_specs"
    key_name VARCHAR(50) NOT NULL,  -- "warranty_months", "origin"
    name VARCHAR(255) NOT NULL,     -- "Thời hạn bảo hành"
    type VARCHAR(50) NOT NULL,      -- "string", "number", "json", "date", "boolean"
    owner_type VARCHAR(50) NOT NULL,-- "Product", "Variant", "Customer", "Order"
    description VARCHAR(255) NULL,
    UNIQUE KEY uq_meta_def (namespace, key_name, owner_type)
);

-- Giá trị thực tế của từng entity
CREATE TABLE metafields (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    definition_id BIGINT UNSIGNED NULL,
    owner_type VARCHAR(50) NOT NULL, -- "Product", "Customer",...
    owner_id BIGINT UNSIGNED NOT NULL,
    namespace VARCHAR(50) NOT NULL,
    key_name VARCHAR(50) NOT NULL,
    value JSON NOT NULL, -- Lưu đa kiểu dữ liệu an toàn
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    INDEX idx_meta_owner (owner_type, owner_id),
    FOREIGN KEY (definition_id) REFERENCES metafield_definitions(id) ON DELETE SET NULL
);
```

#### `seo_metadata` (Dữ liệu SEO chuẩn Google & OpenGraph)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `entity_type` | VARCHAR(50) | NOT NULL | | `Product`, `Category`, `Collection`, `Page` |
| `entity_id` | BIGINT UNSIGNED | NOT NULL | | ID bản ghi tương ứng |
| `meta_title` | VARCHAR(255) | NULL | NULL | Thẻ `<title>` |
| `meta_description` | VARCHAR(500) | NULL | NULL | Thẻ `<meta name="description">` |
| `canonical_url` | VARCHAR(500) | NULL | NULL | URL gốc chuẩn |
| `og_image_id` | BIGINT UNSIGNED | FK -> `media(id)` ON DELETE SET NULL | NULL | Ảnh preview mạng xã hội |
| `schema_json` | JSON | NULL | NULL | Structured Data Schema.org (JSON-LD) |
| *Ràng buộc* | UNIQUE KEY (`entity_type`, `entity_id`) | | | 1 thực thể có 1 bản ghi SEO |

---

## 2. CUSTOMERS, CARTS & CHECKOUT (KHÁCH HÀNG & PHIÊN MUA SẮM)

#### `customers` (Khách hàng)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID khách hàng |
| `name` | VARCHAR(255) | NOT NULL | | Họ tên |
| `email` | VARCHAR(255) | NULL, INDEX | NULL | Email |
| `phone` | VARCHAR(32) | NOT NULL, INDEX | | Số điện thoại |
| `password` | VARCHAR(255) | NULL | NULL | Mật khẩu hash (nếu có tài khoản) |
| `gender` | ENUM | 'male','female','other' | NULL | Giới tính |
| `birthday` | DATE | NULL | NULL | Ngày sinh (phục vụ tặng quà/voucher) |
| `total_spent` | DECIMAL(14,2)| NOT NULL | 0.00 | Tổng tiền đã mua tích lũy |
| `orders_count` | INT UNSIGNED | NOT NULL | 0 | Tổng số đơn hàng hoàn tất |
| `loyalty_points`| INT | NOT NULL | 0 | Điểm thưởng hiện có |
| `tags` | JSON | NULL | NULL | Tags: `["vip", "sỉ", "mua_nhieu"]` |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Khóa |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP | NULL | NULL | Thời gian cập nhật |

#### `customer_addresses` (Sổ địa chỉ khách hàng)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `customer_id` | BIGINT UNSIGNED | FK -> `customers(id)` ON DELETE CASCADE | | ID khách hàng |
| `receiver_name` | VARCHAR(255) | NOT NULL | | Tên người nhận hàng |
| `phone` | VARCHAR(32) | NOT NULL | | SĐT nhận hàng |
| `province_id` | INT | NOT NULL | | Mã Tỉnh/Thành phố |
| `district_id` | INT | NOT NULL | | Mã Quận/Huyện |
| `ward_id` | INT | NOT NULL | | Mã Phường/Xã |
| `detail_address` | VARCHAR(255) | NOT NULL | | Số nhà, tên đường |
| `is_default_shipping` | BOOLEAN | NOT NULL | FALSE | Địa chỉ giao hàng mặc định |
| `is_default_billing` | BOOLEAN | NOT NULL | FALSE | Địa chỉ xuất hóa đơn mặc định |

#### `customer_segments` & `segment_rules` (Phân khúc khách hàng tự động)
```sql
CREATE TABLE customer_segments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL, -- "Khách VIP chi tiêu > 5tr", "Khách bỏ quên giỏ hàng"
    description VARCHAR(255) NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL
);

CREATE TABLE segment_rules (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    segment_id BIGINT UNSIGNED NOT NULL,
    field VARCHAR(50) NOT NULL, -- "total_spent", "orders_count", "last_order_days"
    operator VARCHAR(20) NOT NULL, -- ">", "<=", "contains"
    value VARCHAR(255) NOT NULL,
    FOREIGN KEY (segment_id) REFERENCES customer_segments(id) ON DELETE CASCADE
);
```

#### `loyalty_transactions` (Sổ cái lịch sử cộng/trừ điểm thưởng)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `customer_id` | BIGINT UNSIGNED | FK -> `customers(id)` ON DELETE CASCADE | | ID khách hàng |
| `order_id` | BIGINT UNSIGNED | NULL | NULL | Đơn hàng phát sinh giao dịch điểm |
| `points` | INT | NOT NULL | | Điểm cộng (+) hoặc điểm tiêu (-) |
| `balance_after` | INT | NOT NULL | | Số dư điểm sau giao dịch |
| `type` | ENUM | 'earn','redeem','expire','adjust' | NOT NULL | Loại giao dịch |
| `note` | VARCHAR(255) | NULL | NULL | Lý do (`Mua đơn ORD-01`, `Đổi voucher`) |
| `created_at` | TIMESTAMP | NOT NULL | CURRENT_TIMESTAMP | Thời gian ghi sổ |

#### `carts` & `cart_items` (Giỏ hàng)
```sql
CREATE TABLE carts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id BIGINT UNSIGNED NULL,
    session_id VARCHAR(128) NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    INDEX idx_cart_owner (customer_id, session_id),
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
);

CREATE TABLE cart_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cart_id BIGINT UNSIGNED NOT NULL,
    variant_id BIGINT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP NULL,
    UNIQUE KEY uq_cart_sku (cart_id, variant_id),
    FOREIGN KEY (cart_id) REFERENCES carts(id) ON DELETE CASCADE,
    FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE CASCADE
);
```

#### `checkouts` & `checkout_items` (Phiên Checkout - Tách riêng để tính toán & chống rớt đơn)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | VARCHAR(64) | PK | | Token định danh phiên checkout (`chk_xyz123`) |
| `cart_id` | BIGINT UNSIGNED | NULL | NULL | Gốc từ giỏ hàng nào |
| `customer_id` | BIGINT UNSIGNED | NULL | NULL | ID khách hàng |
| `email` | VARCHAR(255) | NULL | NULL | Email điền lúc checkout |
| `phone` | VARCHAR(32) | NULL | NULL | SĐT điền lúc checkout |
| `shipping_address` | JSON | NULL | NULL | Thông tin địa chỉ nhận hàng tạm |
| `subtotal` | DECIMAL(14,2)| NOT NULL | 0.00 | Tiền hàng tạm tính |
| `discount_amount`| DECIMAL(14,2)| NOT NULL | 0.00 | Tiền giảm giá |
| `shipping_fee` | DECIMAL(14,2)| NOT NULL | 0.00 | Phí ship ước tính theo địa chỉ |
| `tax_amount` | DECIMAL(14,2)| NOT NULL | 0.00 | Thuế VAT tạm tính |
| `total` | DECIMAL(14,2)| NOT NULL | 0.00 | Tổng tiền cuối cùng |
| `coupon_code` | VARCHAR(50) | NULL | NULL | Mã voucher đang áp |
| `completed_at` | TIMESTAMP | NULL | NULL | Thời điểm chuyển thành Order thành công |
| `abandoned_at` | TIMESTAMP | NULL | NULL | Thời điểm đánh dấu bỏ quên giỏ để gửi Zalo/Email |
| `expires_at` | TIMESTAMP | NOT NULL | | Hạn giữ phiên checkout (vd: 60 phút) |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo |

---

## 3. ORDERS, TRANSACTIONS & FULFILLMENT (ĐƠN HÀNG, THANH TOÁN & GIAO VẬN)

#### `sales_channels` (Kênh bán hàng Omnichannel)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `name` | VARCHAR(100) | NOT NULL | | `Online Store`, `POS Cửa hàng 1`, `TikTok Shop`, `Shopee` |
| `code` | VARCHAR(50) | UNIQUE, NOT NULL | | `web`, `pos_01`, `tiktok`, `shopee` |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Trạng thái |

#### `orders` (Đơn hàng)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `order_number` | VARCHAR(32) | UNIQUE, NOT NULL | | Mã đơn hiển thị (vd: `ORD-20260905-001`) |
| `checkout_id` | VARCHAR(64) | NULL | NULL | Nguồn gốc từ phiên checkout |
| `sales_channel_id`| BIGINT UNSIGNED | FK -> `sales_channels(id)` | | Kênh bán phát sinh đơn |
| `customer_id` | BIGINT UNSIGNED | FK -> `customers(id)` ON DELETE SET NULL | NULL | Khách hàng |
| `status` | ENUM | 'open','archived','cancelled' | 'open' | Vòng đời đơn hàng |
| `financial_status`| ENUM | 'pending','authorized','paid','partially_paid','refunded','voided' | 'pending' | Trạng thái dòng tiền |
| `fulfillment_status`| ENUM | 'unfulfilled','partially_fulfilled','fulfilled' | 'unfulfilled' | Trạng thái giao hàng tổng |
| `subtotal` | DECIMAL(14,2)| NOT NULL | | Tiền hàng gốc |
| `discount_total` | DECIMAL(14,2)| NOT NULL | 0.00 | Tổng tiền giảm giá |
| `shipping_total` | DECIMAL(14,2)| NOT NULL | 0.00 | Phí ship thu khách |
| `tax_total` | DECIMAL(14,2)| NOT NULL | 0.00 | Tổng thuế VAT |
| `grand_total` | DECIMAL(14,2)| NOT NULL | | Tổng tiền thanh toán cuối |
| `shipping_address` | JSON | NOT NULL | | Snapshot địa chỉ nhận hàng |
| `billing_address` | JSON | NULL | NULL | Snapshot địa chỉ xuất hóa đơn |
| `notes` | TEXT | NULL | NULL | Ghi chú khách/nội bộ |
| `created_at` | TIMESTAMP | NULL | NULL | Thời gian tạo đơn |
| `updated_at` | TIMESTAMP | NULL | NULL | Thời gian cập nhật |

#### `order_items` (Chi tiết đơn hàng - Snapshot bất biến)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `order_id` | BIGINT UNSIGNED | FK -> `orders(id)` ON DELETE CASCADE | | ID đơn hàng |
| `variant_id` | BIGINT UNSIGNED | FK -> `product_variants(id)` ON DELETE SET NULL | NULL | SKU gốc |
| `product_name` | VARCHAR(255) | NOT NULL | | Snapshot tên SP |
| `variant_title`| VARCHAR(255) | NULL | NULL | Snapshot tên biến thể |
| `sku` | VARCHAR(64) | NOT NULL | | Snapshot SKU |
| `price` | DECIMAL(14,2)| NOT NULL | | Giá bán lúc mua |
| `cost_price` | DECIMAL(14,2)| NULL | NULL | Giá vốn lúc mua (tính lãi gộp) |
| `quantity` | INT UNSIGNED | NOT NULL | | Số lượng mua |
| `fulfilled_quantity` | INT UNSIGNED | NOT NULL | 0 | Số lượng đã đóng gói giao |
| `total` | DECIMAL(14,2)| NOT NULL | | Thành tiền (`price * quantity`) |
| `options_snapshot` | JSON | NULL | NULL | Snapshot options: `{"size":"L"}` |

#### `order_transactions` (Sổ cái giao dịch thanh toán - Transaction Ledger)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `order_id` | BIGINT UNSIGNED | FK -> `orders(id)` ON DELETE CASCADE | | ID đơn hàng |
| `parent_id` | BIGINT UNSIGNED | FK -> `order_transactions(id)` | NULL | ID transaction gốc (vd: capture cho authorization) |
| `gateway` | VARCHAR(50) | NOT NULL | | Cổng: `vnpay`, `momo`, `vietqr`, `cod`, `zalopay` |
| `type` | ENUM | 'authorization','capture','sale','void','refund' | NOT NULL | Nghiệp vụ giao dịch |
| `amount` | DECIMAL(14,2)| NOT NULL | | Số tiền giao dịch |
| `status` | ENUM | 'pending','success','failure','error' | 'pending' | Trạng thái giao dịch |
| `gateway_transaction_id` | VARCHAR(100)| NULL, INDEX | NULL | Mã giao dịch phía Bank/Cổng |
| `payload` | JSON | NULL | NULL | Raw webhook IPN data |
| `processed_at` | TIMESTAMP | NULL | NULL | Thời điểm hoàn tất giao dịch |
| `created_at` | TIMESTAMP | NOT NULL | CURRENT_TIMESTAMP | Thời gian tạo |

#### `fulfillments` & `fulfillment_items` (Giao hàng theo đợt & Tách kho giao hàng)
```sql
-- Đợt giao hàng (Một đơn hàng có thể có nhiều đợt giao từ các kho khác nhau)
CREATE TABLE fulfillments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    location_id BIGINT UNSIGNED NOT NULL, -- Xuất từ kho/chi nhánh nào
    tracking_number VARCHAR(100) NULL,   -- Mã vận đơn hãng vận chuyển (GHN, GHTK)
    carrier_code VARCHAR(50) NOT NULL,   -- "ghn", "ghtk", "viettel_post", "ahamove"
    shipping_fee DECIMAL(14,2) DEFAULT 0,-- Phí thực trả cho hãng vận chuyển
    cod_amount DECIMAL(14,2) DEFAULT 0,  -- Tiền nhờ hãng thu hộ
    status ENUM('pending','ready_to_pick','picking','in_transit','out_for_delivery','delivered','failed','returned') DEFAULT 'pending',
    shipped_at TIMESTAMP NULL,
    delivered_at TIMESTAMP NULL,
    created_at TIMESTAMP NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (location_id) REFERENCES locations(id)
);

-- Chi tiết món hàng trong từng kiện giao
CREATE TABLE fulfillment_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fulfillment_id BIGINT UNSIGNED NOT NULL,
    order_item_id BIGINT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    FOREIGN KEY (fulfillment_id) REFERENCES fulfillments(id) ON DELETE CASCADE,
    FOREIGN KEY (order_item_id) REFERENCES order_items(id)
);

-- Lịch sử hành trình đơn giao (Webhook đồng bộ từ GHN/GHTK)
CREATE TABLE shipment_tracking_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fulfillment_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(50) NOT NULL,
    description VARCHAR(255) NULL,
    location_text VARCHAR(255) NULL,
    occurred_at TIMESTAMP NOT NULL,
    raw_payload JSON NULL,
    FOREIGN KEY (fulfillment_id) REFERENCES fulfillments(id) ON DELETE CASCADE
);
```

#### `refunds` & `refund_items` (Quản lý hoàn tiền - Tách riêng khỏi trả hàng vật lý)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID hoàn tiền |
| `order_id` | BIGINT UNSIGNED | FK -> `orders(id)` ON DELETE CASCADE | | ID đơn hàng |
| `transaction_id`| BIGINT UNSIGNED| FK -> `order_transactions(id)` | NULL | Giao dịch refund qua cổng |
| `amount` | DECIMAL(14,2)| NOT NULL | | Số tiền hoàn trả |
| `reason` | VARCHAR(255) | NOT NULL | | Lý do hoàn tiền |
| `refunded_by` | BIGINT UNSIGNED | NULL | NULL | ID nhân viên thực hiện |
| `created_at` | TIMESTAMP | NOT NULL | CURRENT_TIMESTAMP | Thời gian hoàn tiền |

#### `order_returns` & `order_return_items` (Xử lý trả hàng vật lý & Nhập lại kho)
```sql
CREATE TABLE order_returns (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    return_number VARCHAR(50) UNIQUE NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    customer_id BIGINT UNSIGNED NOT NULL,
    status ENUM('requested','approved','item_received','completed','rejected') DEFAULT 'requested',
    reason VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
);

CREATE TABLE order_return_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_return_id BIGINT UNSIGNED NOT NULL,
    order_item_id BIGINT UNSIGNED NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    restock_location_id BIGINT UNSIGNED NULL, -- Kho nhập hàng hoàn lại
    return_to_stock BOOLEAN DEFAULT TRUE,     -- Nhập lại kho bán tiếp hay phế phẩm
    FOREIGN KEY (order_return_id) REFERENCES order_returns(id) ON DELETE CASCADE,
    FOREIGN KEY (order_item_id) REFERENCES order_items(id),
    FOREIGN KEY (restock_location_id) REFERENCES locations(id)
);
```

---

## 4. INVENTORY & MULTI-LOCATION (TỒN KHO THEO ĐỊA ĐIỂM CHUẨN SHOPIFY)

#### `locations` (Địa điểm kho / Chi nhánh cửa hàng)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID địa điểm |
| `name` | VARCHAR(255) | NOT NULL | | Tên kho (Kho Tổng HN, Chi nhánh HCM Q1) |
| `code` | VARCHAR(50) | UNIQUE, NOT NULL | | Mã kho (`WH-HN-01`) |
| `address` | VARCHAR(255) | NULL | NULL | Địa chỉ chi tiết |
| `province_id` | INT | NOT NULL | | Tỉnh thành kho đóng chân |
| `district_id` | INT | NOT NULL | | Quận huyện kho |
| `is_fulfillment` | BOOLEAN | NOT NULL | TRUE | Kho có xuất hàng online không |
| `is_default` | BOOLEAN | NOT NULL | FALSE | Kho mặc định xuất hàng |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Tắt |

#### `inventory_levels` (Cân bằng tồn kho đa trạng thái)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `location_id` | BIGINT UNSIGNED | FK -> `locations(id)` ON DELETE CASCADE | | ID kho |
| `variant_id` | BIGINT UNSIGNED | FK -> `product_variants(id)` ON DELETE CASCADE | | ID SKU |
| `on_hand` | INT | NOT NULL | 0 | Số lượng hàng vật lý thực tế trong kho |
| `committed` | INT | NOT NULL | 0 | Hàng đã có khách đặt, đang chờ đóng gói giao |
| `available` | INT | NOT NULL | 0 | Hàng khả dụng sẵn sàng bán (`on_hand - committed`) |
| `incoming` | INT | NOT NULL | 0 | Hàng đang trên đường nhập về kho |
| *Ràng buộc* | UNIQUE KEY (`location_id`, `variant_id`) | | | 1 SKU có 1 bản ghi tồn/kho |

#### `inventory_reservations` (Giữ chỗ tồn kho khi Checkout - Chống Overselling)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `checkout_id` | VARCHAR(64) | NOT NULL, INDEX | | ID phiên checkout giữ hàng |
| `location_id` | BIGINT UNSIGNED | FK -> `locations(id)` ON DELETE CASCADE | | Kho tạm giữ hàng |
| `variant_id` | BIGINT UNSIGNED | FK -> `product_variants(id)` ON DELETE CASCADE | | SKU giữ hàng |
| `quantity` | INT UNSIGNED | NOT NULL | | Số lượng tạm giữ |
| `status` | ENUM | 'reserved','committed','released' | 'reserved' | Trạng thái giữ chỗ |
| `expires_at` | TIMESTAMP | NOT NULL | | Thời điểm hết hạn giữ hàng (vd: sau 15p) |
| `created_at` | TIMESTAMP | NOT NULL | CURRENT_TIMESTAMP | Thời gian giữ chỗ |

#### `inventory_movements` (Sổ cái lịch sử biến động kho)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `location_id` | BIGINT UNSIGNED | FK -> `locations(id)` ON DELETE CASCADE | | ID kho |
| `variant_id` | BIGINT UNSIGNED | FK -> `product_variants(id)` ON DELETE CASCADE | | ID SKU |
| `quantity_delta`| INT | NOT NULL | | Biến động (+/-) |
| `balance_after` | INT | NOT NULL | | Số dư tồn sau biến động |
| `action_type` | ENUM | 'purchase_receive','order_commit','order_fulfill','return_restock','transfer_in','transfer_out','adjustment' | NOT NULL | Nghiệp vụ tác động |
| `reference_type`| VARCHAR(50) | NULL | NULL | Loại chứng từ (`Order`, `Transfer`, `PurchaseOrder`) |
| `reference_id` | VARCHAR(64) | NULL | NULL | ID chứng từ liên quan |
| `created_by` | BIGINT UNSIGNED | NULL | NULL | Nhân viên thực hiện |
| `created_at` | TIMESTAMP | NOT NULL | CURRENT_TIMESTAMP | Thời gian ghi nhận |

#### `stock_transfers` & `stock_transfer_items` (Chuyển kho nội bộ)
```sql
CREATE TABLE stock_transfers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    transfer_number VARCHAR(50) UNIQUE NOT NULL, -- TRF-001
    from_location_id BIGINT UNSIGNED NOT NULL,
    to_location_id BIGINT UNSIGNED NOT NULL,
    status ENUM('draft','in_transit','completed','cancelled') DEFAULT 'draft',
    shipped_at TIMESTAMP NULL,
    received_at TIMESTAMP NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NULL,
    FOREIGN KEY (from_location_id) REFERENCES locations(id),
    FOREIGN KEY (to_location_id) REFERENCES locations(id)
);

CREATE TABLE stock_transfer_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    stock_transfer_id BIGINT UNSIGNED NOT NULL,
    variant_id BIGINT UNSIGNED NOT NULL,
    quantity_sent INT UNSIGNED NOT NULL,
    quantity_received INT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (stock_transfer_id) REFERENCES stock_transfers(id) ON DELETE CASCADE,
    FOREIGN KEY (variant_id) REFERENCES product_variants(id)
);
```

---

## 5. ADVANCED PROMOTION ENGINE (ĐỘNG CƠ KHUYẾN MÃI)

#### `discounts` (Chương trình khuyến mãi)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `title` | VARCHAR(255) | NOT NULL | | Tên chương trình (`Mua 2 Tặng 1`, `Sale 20%`) |
| `type` | ENUM | 'percentage','fixed_amount','free_shipping','buy_x_get_y' | NOT NULL | Loại hình khuyến mãi |
| `value` | DECIMAL(14,2)| NOT NULL | 0.00 | Giá trị giảm (% hoặc số tiền) |
| `target_type` | ENUM | 'all_products','specific_collections','specific_products' | 'all_products' | Phạm vi áp dụng |
| `min_requirement_type` | ENUM | 'none','min_subtotal','min_quantity' | 'none' | Điều kiện tối thiểu |
| `min_requirement_value`| DECIMAL(14,2)| NOT NULL | 0.00 | Giá trị đơn tối thiểu hoặc số lượng tối thiểu |
| `usage_limit_total` | INT UNSIGNED | NULL | NULL | Giới hạn toàn chiến dịch |
| `usage_limit_per_customer` | INT UNSIGNED | NULL | 1 | Giới hạn số lần/mỗi khách |
| `usage_count` | INT UNSIGNED | NOT NULL | 0 | Số lượt đã áp dụng |
| `starts_at` | TIMESTAMP | NOT NULL | | Bắt đầu |
| `ends_at` | TIMESTAMP | NULL | NULL | Kết thúc |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Tắt |

#### `discount_codes` (Mã Voucher áp dụng cho Discount)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `discount_id` | BIGINT UNSIGNED | FK -> `discounts(id)` ON DELETE CASCADE | | ID chương trình |
| `code` | VARCHAR(50) | UNIQUE, NOT NULL | | Mã code nhập (`HE2026`, `FREESHIP`) |
| `usage_count` | INT UNSIGNED | NOT NULL | 0 | Số lượt code đã dùng |

#### `discount_rules` & Targets (Điều kiện nâng cao & Target danh mục/sản phẩm)
```sql
-- Sản phẩm hoặc Bộ sưu tập được áp dụng
CREATE TABLE discount_targets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    discount_id BIGINT UNSIGNED NOT NULL,
    target_type VARCHAR(50) NOT NULL, -- "Product", "Collection", "CustomerSegment"
    target_id BIGINT UNSIGNED NOT NULL,
    FOREIGN KEY (discount_id) REFERENCES discounts(id) ON DELETE CASCADE
);
```

---

## 6. INVOICING, NOTIFICATIONS & ANALYTICS (HÓA ĐƠN VN, THÔNG BÁO & PHỄU CHUYỂN ĐỔI)

#### `invoices` (Hóa đơn bán hàng & Hóa đơn điện tử VAT)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `order_id` | BIGINT UNSIGNED | FK -> `orders(id)` ON DELETE CASCADE | | ID đơn hàng |
| `invoice_number` | VARCHAR(50) | UNIQUE, NOT NULL | | Số hóa đơn VAT |
| `tax_code` | VARCHAR(50) | NULL | NULL | Mã số thuế công ty |
| `company_name` | VARCHAR(255) | NULL | NULL | Tên công ty xuất hóa đơn |
| `company_address`| VARCHAR(255) | NULL | NULL | Địa chỉ công ty |
| `tax_rate` | DECIMAL(5,2)| NOT NULL | 8.00 | Thuế suất VAT (8% hoặc 10%) |
| `tax_amount` | DECIMAL(14,2)| NOT NULL | | Tiền thuế VAT |
| `total_amount` | DECIMAL(14,2)| NOT NULL | | Tổng tiền hóa đơn |
| `einvoice_status`| ENUM | 'pending','issued','cancelled' | 'pending' | Trạng thái đồng bộ E-Invoice (Viettel/Misa) |
| `einvoice_code` | VARCHAR(100)| NULL | NULL | Mã cơ quan thuế cấp |
| `issued_at` | TIMESTAMP | NULL | NULL | Thời điểm phát hành |

#### `notifications`, `notification_templates` & `logs` (Đa kênh Zalo OA, SMS, Email)
```sql
-- Template thông báo (Zalo ZNS, SMS Brandname, Email HTML)
CREATE TABLE notification_templates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event VARCHAR(50) NOT NULL,    -- "order.created", "order.shipping", "abandoned_cart"
    channel ENUM('email','sms','zalo_zns') NOT NULL,
    template_code VARCHAR(100) NULL,-- Mã template Zalo ZNS được duyệt
    content TEXT NOT NULL,
    is_active BOOLEAN DEFAULT TRUE,
    UNIQUE KEY uq_event_channel (event, channel)
);

-- Nhật ký gửi thông báo
CREATE TABLE notification_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    channel ENUM('email','sms','zalo_zns') NOT NULL,
    recipient VARCHAR(255) NOT NULL, -- Email hoặc SĐT
    event VARCHAR(50) NOT NULL,
    status ENUM('sent','failed') NOT NULL,
    response_payload JSON NULL,
    sent_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

#### `analytics_events` (Tracking hành vi phễu chuyển đổi - Conversion Funnel)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `session_id` | VARCHAR(128) | NOT NULL, INDEX | | Phiên duyệt web |
| `customer_id` | BIGINT UNSIGNED | NULL, INDEX | NULL | ID khách hàng nếu đã login |
| `event_name` | VARCHAR(50) | NOT NULL, INDEX | | `product_view`, `search`, `add_to_cart`, `checkout_started`, `purchase` |
| `entity_type` | VARCHAR(50) | NULL | NULL | `Product`, `Collection`, `Order` |
| `entity_id` | BIGINT UNSIGNED | NULL | NULL | ID của đối tượng |
| `properties` | JSON | NULL | NULL | Dữ liệu chi tiết: `{"search_query":"áo thun", "price":250000}` |
| `created_at` | TIMESTAMP | NOT NULL | CURRENT_TIMESTAMP | Thời điểm diễn ra event |

#### `audit_logs` (Nhật ký thao tác nhân viên nội bộ)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, Auto Increment | | ID |
| `staff_id` | BIGINT UNSIGNED | NULL | NULL | Nhân viên thực hiện |
| `action` | VARCHAR(50) | NOT NULL | | `update_product_price`, `cancel_order`, `refund_order` |
| `auditable_type`| VARCHAR(100) | NOT NULL | | `ProductVariant`, `Order`, `Inventory` |
| `auditable_id` | BIGINT UNSIGNED | NOT NULL | | ID bản ghi bị thay đổi |
| `old_values` | JSON | NULL | NULL | Giá trị trước khi sửa |
| `new_values` | JSON | NULL | NULL | Giá trị sau khi sửa |
| `ip_address` | VARCHAR(45) | NULL | NULL | IP nhân viên |
| `created_at` | TIMESTAMP | NOT NULL | CURRENT_TIMESTAMP | Thời gian thao tác |

---

# TỔNG KẾT HỆ THỐNG SCHEMA

1. **Central Database:** 10 bảng (Tenants, Domains, Users, User_Tenants, Plans, Subscriptions, Apps, App_Installations, Webhooks, Webhook_Deliveries).
2. **Tenant Database:** 38 bảng bao phủ toàn diện:
   - **Catalog & Custom Fields:** `products`, `variants`, `attributes`, `attribute_values`, `variant_attribute_values`, `categories`, `collections`, `collection_rules`, `collection_products`, `media`, `product_images`, `metafield_definitions`, `metafields`, `seo_metadata`.
   - **Customers & CRM:** `customers`, `customer_addresses`, `customer_segments`, `segment_rules`, `loyalty_transactions`, `reviews`.
   - **Cart & Checkout:** `carts`, `cart_items`, `checkouts`.
   - **Orders, Payment & Fulfillment:** `sales_channels`, `orders`, `order_items`, `order_transactions`, `fulfillments`, `fulfillment_items`, `shipment_tracking_events`, `refunds`, `order_returns`, `order_return_items`.
   - **Inventory (Shopify Multi-Location):** `locations`, `inventory_levels`, `inventory_reservations`, `inventory_movements`, `stock_transfers`, `stock_transfer_items`.
   - **Promotions & Growth:** `discounts`, `discount_codes`, `discount_targets`.
   - **Vietnam Ops & Analytics:** `invoices`, `notification_templates`, `notification_logs`, `analytics_events`, `audit_logs`, `settings`, `banners`, `pages`.
