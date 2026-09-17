# THIẾT KẾ DATABASE MULTI-TENANT PRODUCTION (SHOPIFY-LIKE & VIETNAM-FIRST)

> **Tech Stack:** Laravel 12 / 13, PHP 8.2+, `stancl/tenancy` v3.8+, Redis, PostgreSQL 15+ (Aiven Cloud / RDS / Self-hosted).  
> **Kiến trúc:** PostgreSQL Schema-per-Tenant (`public` schema cho SaaS Central & App Ecosystem; `tenant_<id>` schema riêng biệt cho từng Merchant Shop).

---

# PHẦN I: CENTRAL SCHEMA (`public` - SAAS PLATFORM & APP ECOSYSTEM)

### 1. `tenants` (Quản lý Merchant Shop)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | VARCHAR(64) | PK | | Slug/UUID định danh shop (vd: `coolmate`, `shop-fashion`) |
| `name` | VARCHAR(255) | NOT NULL | | Tên hiển thị của shop |
| `plan_id` | BIGINT | FK -> `plans(id)` | NULL | Gói cước SaaS đang sử dụng |
| `status` | VARCHAR(30) | NOT NULL | 'trial' | Trạng thái: `trial`, `active`, `suspended`, `expired` |
| `currency` | VARCHAR(10) | NOT NULL | 'VND' | Tiền tệ mặc định |
| `timezone` | VARCHAR(50) | NOT NULL | 'Asia/Ho_Chi_Minh' | Múi giờ merchant |
| `data` | JSONB | NULL | NULL | Metadata cấu hình riêng cho `stancl/tenancy` |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

### 2. `domains` (Tên miền & Subdomain)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `domain` | VARCHAR(255) | UNIQUE, NOT NULL | | Domain (vd: `myshop.vn`, `store.saas.com`, `localhost`) |
| `tenant_id` | VARCHAR(64) | FK -> `tenants(id)` ON DELETE CASCADE | | ID shop sở hữu |
| `is_primary` | BOOLEAN | NOT NULL | TRUE | Domain chính thức của shop |
| `is_fallback`| BOOLEAN | NOT NULL | FALSE | Subdomain mặc định do platform cấp |
| `ssl_status` | VARCHAR(30) | NOT NULL | 'pending' | Trạng thái SSL: `pending`, `active`, `failed` |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

### 3. `users` (Tài khoản Central / Merchant Owner)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `name` | VARCHAR(255) | NOT NULL | | Họ tên chủ shop / admin hệ thống |
| `email` | VARCHAR(255) | UNIQUE, NOT NULL | | Email đăng nhập |
| `password` | VARCHAR(255) | NOT NULL | | Mật khẩu hash |
| `phone` | VARCHAR(32) | NULL | NULL | Số điện thoại |
| `is_super_admin` | BOOLEAN | NOT NULL | FALSE | Quản trị viên cấp cao nhất platform |
| `email_verified_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Xác thực email |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

### 4. `user_tenants` (Mapping User - Tenant & Phân quyền)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `user_id` | BIGINT | FK -> `users(id)` ON DELETE CASCADE | | ID người dùng |
| `tenant_id` | VARCHAR(64) | FK -> `tenants(id)` ON DELETE CASCADE | | ID shop |
| `role` | VARCHAR(30) | NOT NULL | 'owner' | Quyền quản lý merchant: `owner`, `admin`, `staff` |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian gán quyền |
| *Ràng buộc* | UNIQUE (`user_id`, `tenant_id`) | | | 1 user không gán trùng 1 tenant |

### 5. `plans` (Gói cước SaaS)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `name` | VARCHAR(100) | NOT NULL | | Tên gói (`Free`, `Starter`, `Growth`, `Enterprise`) |
| `slug` | VARCHAR(100) | UNIQUE, NOT NULL | | Mã định danh gói cước |
| `price` | NUMERIC(14,2) | NOT NULL | 0.00 | Giá cước |
| `interval` | VARCHAR(20) | NOT NULL | 'month' | Chu kỳ: `month`, `year` |
| `limits` | JSONB | NOT NULL | | Giới hạn: `{"max_products":1000,"max_locations":3,"max_staff":5}` |
| `features` | JSONB | NULL | NULL | Mở khóa: `["api_access","custom_domain","metafields"]` |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Tắt gói |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

### 6. `subscriptions` (Thuê bao dịch vụ & Thanh toán SaaS)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `tenant_id` | VARCHAR(64) | FK -> `tenants(id)` ON DELETE CASCADE | | ID shop |
| `plan_id` | BIGINT | FK -> `plans(id)` | | ID gói cước |
| `status` | VARCHAR(30) | NOT NULL | 'trialing' | Trạng thái: `trialing`, `active`, `past_due`, `cancelled` |
| `starts_at` | TIMESTAMP WITH TIME ZONE | NOT NULL | | Bắt đầu chu kỳ |
| `ends_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Hết hạn chu kỳ |
| `trial_ends_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Hết hạn dùng thử |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

### 7. `apps` (Hệ sinh thái App Platform - 3rd Party Extensions)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID app |
| `name` | VARCHAR(255) | NOT NULL | | Tên ứng dụng (vd: Zalo Marketing, KiotViet Sync) |
| `slug` | VARCHAR(100) | UNIQUE, NOT NULL | | Slug ứng dụng |
| `client_id` | VARCHAR(64) | UNIQUE, NOT NULL | | OAuth Client ID |
| `client_secret` | VARCHAR(128)| NOT NULL | | OAuth Client Secret |
| `redirect_uri`| VARCHAR(500) | NOT NULL | | Callback URL sau xác thực |
| `webhook_url` | VARCHAR(500) | NULL | NULL | URL nhận event từ core |
| `scopes` | JSONB | NOT NULL | | Quyền app yêu cầu: `["read_products","write_orders"]` |
| `is_published`| BOOLEAN | NOT NULL | FALSE | Đã duyệt lên App Store |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

### 8. `app_installations` (App đã cài đặt vào từng Shop)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `app_id` | BIGINT | FK -> `apps(id)` ON DELETE CASCADE | | ID App |
| `tenant_id` | VARCHAR(64) | FK -> `tenants(id)` ON DELETE CASCADE | | ID Shop |
| `access_token` | VARCHAR(255)| NOT NULL | | Token API cấp riêng cho shop |
| `settings` | JSONB | NULL | NULL | Cấu hình riêng của app trong shop |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Trạng thái hoạt động |
| `installed_at` | TIMESTAMP WITH TIME ZONE | NOT NULL | CURRENT_TIMESTAMP | Thời gian cài |
| *Ràng buộc* | UNIQUE (`app_id`, `tenant_id`) | | | 1 shop chỉ cài 1 instance app |

### 9. `webhooks` (Đăng ký Webhook lắng nghe sự kiện)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `tenant_id` | VARCHAR(64) | FK -> `tenants(id)` ON DELETE CASCADE | | ID Shop |
| `app_id` | BIGINT | FK -> `apps(id)` ON DELETE CASCADE | NULL | App tạo webhook (NULL nếu shop tự tạo) |
| `topic` | VARCHAR(100) | NOT NULL | | Tên event (`order.created`, `inventory.updated`) |
| `endpoint_url` | VARCHAR(500) | NOT NULL | | URL nhận webhook |
| `secret` | VARCHAR(128) | NOT NULL | | Khóa ký HMAC SHA-256 xác thực |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Tắt |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

### 10. `webhook_deliveries` (Nhật ký bắn Webhook & Retry)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `webhook_id` | BIGINT | FK -> `webhooks(id)` ON DELETE CASCADE | | ID Webhook |
| `event_id` | VARCHAR(64) | NOT NULL | | ID duy nhất của sự kiện (Idempotency) |
| `payload` | JSONB | NOT NULL | | Nội dung JSON gửi đi |
| `attempt_count` | SMALLINT | NOT NULL | 1 | Số lần đã retry |
| `response_status` | INT | NULL | NULL | HTTP Status Code nhận về (200, 500,...) |
| `response_body` | TEXT | NULL | NULL | Phản hồi từ server nhận |
| `next_retry_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời điểm retry kế tiếp |
| `delivered_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời điểm gửi thành công |
| `created_at` | TIMESTAMP WITH TIME ZONE | NOT NULL | CURRENT_TIMESTAMP | Thời gian bắn event |

---

# PHẦN II: TENANT SCHEMA (`tenant_<id>` - DỮ LIỆU NỘI BỘ TỪNG SHOP)

---

## 1. MEDIA, METAFIELDS, CMS & CATALOG

#### `media` (Quản lý File & Ảnh tập trung)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `disk` | VARCHAR(50) | NOT NULL | 's3' | Driver lưu trữ (`s3`, `local`, `gcs`) |
| `path` | VARCHAR(500) | NOT NULL | | Đường dẫn file trên storage |
| `url` | VARCHAR(500) | NOT NULL | | URL truy cập public / CDN |
| `mime_type` | VARCHAR(100) | NOT NULL | | Kiểu file (`image/jpeg`, `video/mp4`) |
| `size_bytes` | BIGINT | NOT NULL | 0 | Dung lượng file (bytes) |
| `alt_text` | VARCHAR(255) | NULL | NULL | Văn bản thay thế chuẩn SEO |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tải lên |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

#### `categories` (Danh mục sản phẩm phân cấp)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID danh mục |
| `parent_id` | BIGINT | FK -> `categories(id)` ON DELETE SET NULL | NULL | Danh mục cha |
| `name` | VARCHAR(255) | NOT NULL | | Tên danh mục |
| `slug` | VARCHAR(255) | UNIQUE, NOT NULL | | Đường dẫn tĩnh |
| `image_id` | BIGINT | FK -> `media(id)` ON DELETE SET NULL | NULL | Ảnh đại diện |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Trạng thái hiển thị |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

#### `collections` (Bộ sưu tập sản phẩm - Manual & Smart)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `title` | VARCHAR(255) | NOT NULL | | Tên bộ sưu tập (vd: Summer Sale, Áo Nam Hot) |
| `slug` | VARCHAR(255) | UNIQUE, NOT NULL | | Handle URL |
| `description` | TEXT | NULL | NULL | Mô tả bộ sưu tập |
| `image_id` | BIGINT | FK -> `media(id)` ON DELETE SET NULL | NULL | Ảnh cover |
| `type` | VARCHAR(30) | NOT NULL | 'manual' | `manual` (chọn tay) hoặc `automated` (match rule) |
| `rules_match_type` | VARCHAR(20) | NOT NULL | 'all' | `all` (thỏa mãn tất cả) hoặc `any` (thỏa mãn 1 rule) |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Tắt |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

#### `collection_rules` (Rule lọc cho Automated Collections)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `collection_id` | BIGINT | FK -> `collections(id)` ON DELETE CASCADE | | ID bộ sưu tập |
| `field` | VARCHAR(50) | NOT NULL | | Trường so sánh (`tag`, `price`, `vendor`, `title`) |
| `operator` | VARCHAR(30) | NOT NULL | | `equals`, `not_equals`, `greater_than`, `less_than`, `contains` |
| `value` | VARCHAR(255) | NOT NULL | | Giá trị điều kiện (vd: `500000`, `AO-NAM`) |

#### `collection_products` (Sản phẩm thuộc bộ sưu tập)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `collection_id` | BIGINT | FK -> `collections(id)` ON DELETE CASCADE | | ID bộ sưu tập |
| `product_id` | BIGINT | FK -> `products(id)` ON DELETE CASCADE | | ID sản phẩm |
| `sort_order` | INT | NOT NULL | 0 | Thứ tự sắp xếp hiển thị |
| *Ràng buộc* | UNIQUE (`collection_id`, `product_id`) | | | Tránh trùng lặp sản phẩm |

#### `products` (Sản phẩm cha)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID sản phẩm |
| `category_id` | BIGINT | FK -> `categories(id)` ON DELETE SET NULL | NULL | ID danh mục |
| `name` | VARCHAR(255) | NOT NULL | | Tên sản phẩm |
| `slug` | VARCHAR(255) | UNIQUE, NOT NULL | | Đường dẫn tĩnh (duy nhất trong shop) |
| `description` | TEXT | NULL | NULL | Nội dung chi tiết |
| `brand` | VARCHAR(100) | NULL | NULL | Thương hiệu |
| `base_price` | NUMERIC(14,2)| NOT NULL | 0.00 | Giá niêm yết cơ sở |
| `tags` | JSONB | NULL | NULL | Tag phân loại: `["ao-nam", "cotton", "hot"]` |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Tắt |
| `deleted_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Xóa mềm (SoftDeletes) |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

#### `attributes` & `attribute_values` (Thuộc tính & Giá trị biến thể)
```sql
-- Thuộc tính: Size, Màu, RAM...
CREATE TABLE attributes (
    id BIGSERIAL PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    code VARCHAR(50) UNIQUE NOT NULL,
    type VARCHAR(30) DEFAULT 'select',
    created_at TIMESTAMP WITH TIME ZONE NULL,
    updated_at TIMESTAMP WITH TIME ZONE NULL
);

-- Giá trị: S, M, L, Đỏ, 16GB...
CREATE TABLE attribute_values (
    id BIGSERIAL PRIMARY KEY,
    attribute_id BIGINT NOT NULL,
    value VARCHAR(100) NOT NULL,
    label VARCHAR(100) NULL,
    color_code VARCHAR(20) NULL,
    FOREIGN KEY (attribute_id) REFERENCES attributes(id) ON DELETE CASCADE
);
```

#### `product_variants` (Biến thể SKU bán hàng)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID biến thể |
| `product_id` | BIGINT | FK -> `products(id)` ON DELETE CASCADE | | ID sản phẩm cha |
| `sku` | VARCHAR(64) | UNIQUE, NOT NULL | | Mã định danh quản lý SKU |
| `barcode` | VARCHAR(64) | NULL | NULL | Mã vạch (EAN/UPC) |
| `price` | NUMERIC(14,2)| NOT NULL | | Giá bán lẻ |
| `cost_price` | NUMERIC(14,2)| NULL | NULL | Giá vốn nhập hàng |
| `compare_at_price` | NUMERIC(14,2)| NULL | NULL | Giá gốc trước giảm giá |
| `weight_grams` | INT | NOT NULL | 0 | Khối lượng (gram) để tính cước ship |
| `options_summary` | JSONB | NULL | NULL | Cache nhanh: `{"size":"L","color":"Đỏ"}` |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Mở bán / Tạm dừng |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

#### `variant_attribute_values` (Pivot Biến thể - Thuộc tính)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `variant_id` | BIGINT | FK -> `product_variants(id)` ON DELETE CASCADE | | ID biến thể |
| `attribute_id` | BIGINT | FK -> `attributes(id)` ON DELETE CASCADE | | ID thuộc tính |
| `attribute_value_id` | BIGINT | FK -> `attribute_values(id)` ON DELETE CASCADE | | ID giá trị |
| *Ràng buộc* | UNIQUE (`variant_id`, `attribute_id`) | | | 1 biến thể có 1 giá trị/thuộc tính |

#### `product_images` (Gán ảnh cho sản phẩm / biến thể màu)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `product_id` | BIGINT | FK -> `products(id)` ON DELETE CASCADE | | ID sản phẩm |
| `variant_id` | BIGINT | FK -> `product_variants(id)` ON DELETE SET NULL | NULL | Gán riêng cho biến thể màu |
| `media_id` | BIGINT | FK -> `media(id)` ON DELETE CASCADE | | ID ảnh từ bảng `media` |
| `is_thumbnail` | BOOLEAN | NOT NULL | FALSE | Ảnh đại diện chính |
| `sort_order` | INT | NOT NULL | 0 | Thứ tự hiển thị |

#### `metafield_definitions` & `metafields` (Custom Fields mở rộng linh hoạt)
```sql
CREATE TABLE metafield_definitions (
    id BIGSERIAL PRIMARY KEY,
    namespace VARCHAR(50) NOT NULL, -- "custom", "vietnam_specs"
    key_name VARCHAR(50) NOT NULL,  -- "warranty_months", "origin"
    name VARCHAR(255) NOT NULL,     -- "Thời hạn bảo hành"
    type VARCHAR(50) NOT NULL,      -- "string", "number", "json", "date", "boolean"
    owner_type VARCHAR(50) NOT NULL,-- "Product", "Variant", "Customer", "Order"
    description VARCHAR(255) NULL,
    CONSTRAINT uq_meta_def UNIQUE (namespace, key_name, owner_type)
);

CREATE TABLE metafields (
    id BIGSERIAL PRIMARY KEY,
    definition_id BIGINT NULL,
    owner_type VARCHAR(50) NOT NULL, -- "Product", "Customer",...
    owner_id BIGINT NOT NULL,
    namespace VARCHAR(50) NOT NULL,
    key_name VARCHAR(50) NOT NULL,
    value JSONB NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE NULL,
    updated_at TIMESTAMP WITH TIME ZONE NULL,
    FOREIGN KEY (definition_id) REFERENCES metafield_definitions(id) ON DELETE SET NULL
);
CREATE INDEX idx_meta_owner ON metafields (owner_type, owner_id);
```

#### `seo_metadata` (Dữ liệu SEO chuẩn Google & OpenGraph)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `entity_type` | VARCHAR(50) | NOT NULL | | `Product`, `Category`, `Collection`, `Page` |
| `entity_id` | BIGINT | NOT NULL | | ID bản ghi tương ứng |
| `meta_title` | VARCHAR(255) | NULL | NULL | Thẻ `<title>` |
| `meta_description` | VARCHAR(500) | NULL | NULL | Thẻ `<meta name="description">` |
| `canonical_url` | VARCHAR(500) | NULL | NULL | URL gốc chuẩn |
| `og_image_id` | BIGINT | FK -> `media(id)` ON DELETE SET NULL | NULL | Ảnh preview mạng xã hội |
| `schema_json` | JSONB | NULL | NULL | Structured Data Schema.org (JSON-LD) |
| *Ràng buộc* | UNIQUE (`entity_type`, `entity_id`) | | | 1 thực thể có 1 bản ghi SEO |

#### `pages`, `banners` & `settings` (CMS & Cấu hình Cửa Hàng)
```sql
-- Trang tĩnh (Giới thiệu, Chính sách, Điều khoản)
CREATE TABLE pages (
    id BIGSERIAL PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    slug VARCHAR(255) UNIQUE NOT NULL,
    content TEXT NULL,
    is_published BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP WITH TIME ZONE NULL,
    updated_at TIMESTAMP WITH TIME ZONE NULL
);

-- Banners quảng cáo & Slider trang chủ
CREATE TABLE banners (
    id BIGSERIAL PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    image_id BIGINT NOT NULL,
    link_url VARCHAR(500) NULL,
    position VARCHAR(50) NOT NULL DEFAULT 'home_main_slider',
    sort_order INT NOT NULL DEFAULT 0,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP WITH TIME ZONE NULL,
    updated_at TIMESTAMP WITH TIME ZONE NULL,
    FOREIGN KEY (image_id) REFERENCES media(id) ON DELETE CASCADE
);

-- Cấu hình Key-Value của từng Store
CREATE TABLE settings (
    id BIGSERIAL PRIMARY KEY,
    key VARCHAR(100) UNIQUE NOT NULL,
    value JSONB NULL,
    group_name VARCHAR(50) NOT NULL DEFAULT 'general',
    created_at TIMESTAMP WITH TIME ZONE NULL,
    updated_at TIMESTAMP WITH TIME ZONE NULL
);
```

---

## 2. CUSTOMERS, CRM & REVIEWS

#### `customers` (Khách hàng)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID khách hàng |
| `name` | VARCHAR(255) | NOT NULL | | Họ tên |
| `email` | VARCHAR(255) | NULL, INDEX | NULL | Email |
| `phone` | VARCHAR(32) | NOT NULL, INDEX | | Số điện thoại |
| `password` | VARCHAR(255) | NULL | NULL | Mật khẩu hash (nếu có tài khoản) |
| `gender` | VARCHAR(20) | NULL | NULL | `male`, `female`, `other` |
| `birthday` | DATE | NULL | NULL | Ngày sinh (phục vụ tặng quà/voucher) |
| `total_spent` | NUMERIC(14,2)| NOT NULL | 0.00 | Tổng tiền đã mua tích lũy |
| `orders_count` | INT | NOT NULL | 0 | Tổng số đơn hàng hoàn tất |
| `loyalty_points`| INT | NOT NULL | 0 | Điểm thưởng hiện có |
| `tags` | JSONB | NULL | NULL | Tags: `["vip", "sỉ", "mua_nhieu"]` |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Khóa |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

#### `customer_addresses` (Sổ địa chỉ khách hàng)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `customer_id` | BIGINT | FK -> `customers(id)` ON DELETE CASCADE | | ID khách hàng |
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
    id BIGSERIAL PRIMARY KEY,
    name VARCHAR(255) NOT NULL, -- "Khách VIP chi tiêu > 5tr", "Khách bỏ quên giỏ hàng"
    description VARCHAR(255) NULL,
    created_at TIMESTAMP WITH TIME ZONE NULL,
    updated_at TIMESTAMP WITH TIME ZONE NULL
);

CREATE TABLE segment_rules (
    id BIGSERIAL PRIMARY KEY,
    segment_id BIGINT NOT NULL,
    field VARCHAR(50) NOT NULL, -- "total_spent", "orders_count", "last_order_days"
    operator VARCHAR(20) NOT NULL, -- ">", "<=", "contains"
    value VARCHAR(255) NOT NULL,
    FOREIGN KEY (segment_id) REFERENCES customer_segments(id) ON DELETE CASCADE
);
```

#### `loyalty_transactions` (Sổ cái lịch sử cộng/trừ điểm thưởng)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `customer_id` | BIGINT | FK -> `customers(id)` ON DELETE CASCADE | | ID khách hàng |
| `order_id` | BIGINT | NULL | NULL | Đơn hàng phát sinh giao dịch điểm |
| `points` | INT | NOT NULL | | Điểm cộng (+) hoặc điểm tiêu (-) |
| `balance_after` | INT | NOT NULL | | Số dư điểm sau giao dịch |
| `type` | VARCHAR(30) | NOT NULL | | Loại: `earn`, `redeem`, `expire`, `adjust` |
| `note` | VARCHAR(255) | NULL | NULL | Lý do (`Mua đơn ORD-01`, `Đổi voucher`) |
| `created_at` | TIMESTAMP WITH TIME ZONE | NOT NULL | CURRENT_TIMESTAMP | Thời gian ghi sổ |

#### `reviews` (Đánh giá & Bình luận sản phẩm)
```sql
CREATE TABLE reviews (
    id BIGSERIAL PRIMARY KEY,
    product_id BIGINT NOT NULL,
    customer_id BIGINT NULL,
    order_id BIGINT NULL,
    rating SMALLINT NOT NULL CHECK (rating >= 1 AND rating <= 5),
    title VARCHAR(255) NULL,
    comment TEXT NULL,
    images JSONB NULL, -- Danh sách url ảnh đánh giá
    is_verified_purchase BOOLEAN NOT NULL DEFAULT FALSE,
    is_approved BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP WITH TIME ZONE NULL,
    updated_at TIMESTAMP WITH TIME ZONE NULL,
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL
);
CREATE INDEX idx_review_product ON reviews (product_id, is_approved);
```

---

## 3. CARTS, CHECKOUT & INVENTORY SAFETY

#### `carts` & `cart_items` (Giỏ hàng)
```sql
CREATE TABLE carts (
    id BIGSERIAL PRIMARY KEY,
    customer_id BIGINT NULL,
    session_id VARCHAR(128) NULL,
    created_at TIMESTAMP WITH TIME ZONE NULL,
    updated_at TIMESTAMP WITH TIME ZONE NULL,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
);
CREATE INDEX idx_cart_owner ON carts (customer_id, session_id);

CREATE TABLE cart_items (
    id BIGSERIAL PRIMARY KEY,
    cart_id BIGINT NOT NULL,
    variant_id BIGINT NOT NULL,
    quantity INT NOT NULL DEFAULT 1 CHECK (quantity > 0),
    created_at TIMESTAMP WITH TIME ZONE NULL,
    updated_at TIMESTAMP WITH TIME ZONE NULL,
    CONSTRAINT uq_cart_sku UNIQUE (cart_id, variant_id),
    FOREIGN KEY (cart_id) REFERENCES carts(id) ON DELETE CASCADE,
    FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE CASCADE
);
```

#### `checkouts` & `checkout_items` (Phiên Checkout - Tách biệt để snapshot & chống rớt đơn)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | VARCHAR(64) | PK | | Token phiên checkout (`chk_xyz123`) |
| `cart_id` | BIGINT | NULL | NULL | Gốc từ giỏ hàng nào |
| `customer_id` | BIGINT | NULL | NULL | ID khách hàng |
| `email` | VARCHAR(255) | NULL | NULL | Email điền lúc checkout |
| `phone` | VARCHAR(32) | NULL | NULL | SĐT điền lúc checkout |
| `shipping_address` | JSONB | NULL | NULL | Snapshot địa chỉ nhận hàng tạm |
| `shipping_method_id` | VARCHAR(50) | NULL | NULL | Phương thức ship đã chọn (`ghn_express`, `ghtk`) |
| `subtotal` | NUMERIC(14,2)| NOT NULL | 0.00 | Tiền hàng tạm tính |
| `discount_amount`| NUMERIC(14,2)| NOT NULL | 0.00 | Tiền giảm giá |
| `shipping_fee` | NUMERIC(14,2)| NOT NULL | 0.00 | Phí ship ước tính |
| `tax_amount` | NUMERIC(14,2)| NOT NULL | 0.00 | Thuế VAT tạm tính |
| `total` | NUMERIC(14,2)| NOT NULL | 0.00 | Tổng tiền cuối cùng |
| `coupon_code` | VARCHAR(50) | NULL | NULL | Mã voucher đang áp |
| `completed_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời điểm chuyển thành Order |
| `abandoned_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Đánh dấu bỏ quên giỏ |
| `expires_at` | TIMESTAMP WITH TIME ZONE | NOT NULL | | Hạn giữ phiên checkout (vd: 60 phút) |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

```sql
CREATE TABLE checkout_items (
    id BIGSERIAL PRIMARY KEY,
    checkout_id VARCHAR(64) NOT NULL,
    variant_id BIGINT NOT NULL,
    quantity INT NOT NULL CHECK (quantity > 0),
    price NUMERIC(14,2) NOT NULL,
    total NUMERIC(14,2) NOT NULL,
    FOREIGN KEY (checkout_id) REFERENCES checkouts(id) ON DELETE CASCADE,
    FOREIGN KEY (variant_id) REFERENCES product_variants(id) ON DELETE CASCADE
);
```

---

## 4. ORDERS, TRANSACTIONS & FULFILLMENT

#### `sales_channels` (Kênh bán hàng Omnichannel)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `name` | VARCHAR(100) | NOT NULL | | `Online Store`, `POS Cửa hàng 1`, `TikTok Shop`, `Shopee` |
| `code` | VARCHAR(50) | UNIQUE, NOT NULL | | `web`, `pos_01`, `tiktok`, `shopee` |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Trạng thái |

#### `orders` (Đơn hàng)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `order_number` | VARCHAR(32) | UNIQUE, NOT NULL | | Mã đơn hiển thị (vd: `ORD-20260905-001`) |
| `checkout_id` | VARCHAR(64) | NULL | NULL | Nguồn gốc từ phiên checkout |
| `sales_channel_id`| BIGINT | FK -> `sales_channels(id)` | | Kênh bán phát sinh đơn |
| `customer_id` | BIGINT | FK -> `customers(id)` ON DELETE SET NULL | NULL | Khách hàng |
| `status` | VARCHAR(30) | NOT NULL | 'open' | Vòng đời đơn: `open`, `archived`, `cancelled` |
| `financial_status`| VARCHAR(30)| NOT NULL | 'pending' | `pending`, `authorized`, `paid`, `partially_paid`, `refunded`, `voided` |
| `fulfillment_status`| VARCHAR(30)| NOT NULL | 'unfulfilled'| `unfulfilled`, `partially_fulfilled`, `fulfilled` |
| `payment_method` | VARCHAR(50) | NOT NULL | 'cod' | `cod`, `vnpay`, `momo`, `vietqr`, `zalopay` |
| `subtotal` | NUMERIC(14,2)| NOT NULL | | Tiền hàng gốc |
| `discount_total` | NUMERIC(14,2)| NOT NULL | 0.00 | Tổng tiền giảm giá |
| `shipping_total` | NUMERIC(14,2)| NOT NULL | 0.00 | Phí ship thu khách |
| `tax_total` | NUMERIC(14,2)| NOT NULL | 0.00 | Tổng thuế VAT |
| `grand_total` | NUMERIC(14,2)| NOT NULL | | Tổng tiền thanh toán cuối |
| `shipping_address` | JSONB | NOT NULL | | Snapshot địa chỉ nhận hàng |
| `billing_address` | JSONB | NULL | NULL | Snapshot địa chỉ xuất hóa đơn |
| `notes` | TEXT | NULL | NULL | Ghi chú khách/nội bộ |
| `created_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian tạo đơn |
| `updated_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời gian cập nhật |

#### `order_items` (Chi tiết đơn hàng - Snapshot bất biến)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `order_id` | BIGINT | FK -> `orders(id)` ON DELETE CASCADE | | ID đơn hàng |
| `variant_id` | BIGINT | FK -> `product_variants(id)` ON DELETE SET NULL | NULL | SKU gốc |
| `product_name` | VARCHAR(255) | NOT NULL | | Snapshot tên SP |
| `variant_title`| VARCHAR(255) | NULL | NULL | Snapshot tên biến thể |
| `sku` | VARCHAR(64) | NOT NULL | | Snapshot SKU |
| `price` | NUMERIC(14,2)| NOT NULL | | Giá bán lúc mua |
| `cost_price` | NUMERIC(14,2)| NULL | NULL | Giá vốn lúc mua (tính lãi gộp) |
| `quantity` | INT | NOT NULL | | Số lượng mua |
| `fulfilled_quantity` | INT | NOT NULL | 0 | Số lượng đã đóng gói giao |
| `total` | NUMERIC(14,2)| NOT NULL | | Thành tiền (`price * quantity`) |
| `options_snapshot` | JSONB | NULL | NULL | Snapshot options: `{"size":"L"}` |

#### `order_transactions` (Sổ cái giao dịch thanh toán - Transaction Ledger)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `order_id` | BIGINT | FK -> `orders(id)` ON DELETE CASCADE | | ID đơn hàng |
| `parent_id` | BIGINT | FK -> `order_transactions(id)` | NULL | ID transaction gốc (vd: capture cho authorization) |
| `gateway` | VARCHAR(50) | NOT NULL | | Cổng: `vnpay`, `momo`, `vietqr`, `cod`, `zalopay` |
| `type` | VARCHAR(30) | NOT NULL | | Nghiệp vụ: `authorization`, `capture`, `sale`, `void`, `refund` |
| `amount` | NUMERIC(14,2)| NOT NULL | | Số tiền giao dịch |
| `status` | VARCHAR(30) | NOT NULL | 'pending' | Trạng thái: `pending`, `success`, `failure`, `error` |
| `gateway_transaction_id` | VARCHAR(100)| NULL, INDEX | NULL | Mã giao dịch phía Bank/Cổng |
| `payload` | JSONB | NULL | NULL | Raw webhook IPN data |
| `processed_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời điểm hoàn tất giao dịch |
| `created_at` | TIMESTAMP WITH TIME ZONE | NOT NULL | CURRENT_TIMESTAMP | Thời gian tạo |

#### `fulfillments` & `fulfillment_items` (Giao hàng theo đợt & Tách kho giao hàng)
```sql
CREATE TABLE fulfillments (
    id BIGSERIAL PRIMARY KEY,
    order_id BIGINT NOT NULL,
    location_id BIGINT NOT NULL, -- Xuất từ kho/chi nhánh nào
    tracking_number VARCHAR(100) NULL,   -- Mã vận đơn (GHN, GHTK, Viettel Post)
    carrier_code VARCHAR(50) NOT NULL,   -- "ghn", "ghtk", "viettel_post", "ahamove"
    shipping_fee NUMERIC(14,2) DEFAULT 0,-- Phí thực trả cho hãng vận chuyển
    cod_amount NUMERIC(14,2) DEFAULT 0,  -- Tiền nhờ hãng thu hộ
    status VARCHAR(30) DEFAULT 'pending', -- pending, ready_to_pick, picking, in_transit, out_for_delivery, delivered, failed, returned
    shipped_at TIMESTAMP WITH TIME ZONE NULL,
    delivered_at TIMESTAMP WITH TIME ZONE NULL,
    created_at TIMESTAMP WITH TIME ZONE NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (location_id) REFERENCES locations(id)
);

CREATE TABLE fulfillment_items (
    id BIGSERIAL PRIMARY KEY,
    fulfillment_id BIGINT NOT NULL,
    order_item_id BIGINT NOT NULL,
    quantity INT NOT NULL CHECK (quantity > 0),
    FOREIGN KEY (fulfillment_id) REFERENCES fulfillments(id) ON DELETE CASCADE,
    FOREIGN KEY (order_item_id) REFERENCES order_items(id)
);

CREATE TABLE shipment_tracking_events (
    id BIGSERIAL PRIMARY KEY,
    fulfillment_id BIGINT NOT NULL,
    status VARCHAR(50) NOT NULL,
    description VARCHAR(255) NULL,
    location_text VARCHAR(255) NULL,
    occurred_at TIMESTAMP WITH TIME ZONE NOT NULL,
    raw_payload JSONB NULL,
    FOREIGN KEY (fulfillment_id) REFERENCES fulfillments(id) ON DELETE CASCADE
);
```

#### `refunds` & `order_returns` (Quản lý hoàn tiền & Đổi trả hàng vật lý)
```sql
CREATE TABLE refunds (
    id BIGSERIAL PRIMARY KEY,
    order_id BIGINT NOT NULL,
    transaction_id BIGINT NULL,
    amount NUMERIC(14,2) NOT NULL,
    reason VARCHAR(255) NOT NULL,
    refunded_by BIGINT NULL,
    created_at TIMESTAMP WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (transaction_id) REFERENCES order_transactions(id)
);

CREATE TABLE order_returns (
    id BIGSERIAL PRIMARY KEY,
    return_number VARCHAR(50) UNIQUE NOT NULL,
    order_id BIGINT NOT NULL,
    customer_id BIGINT NOT NULL,
    status VARCHAR(30) DEFAULT 'requested', -- requested, approved, item_received, completed, rejected
    reason VARCHAR(255) NOT NULL,
    created_at TIMESTAMP WITH TIME ZONE NULL,
    FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
    FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
);

CREATE TABLE order_return_items (
    id BIGSERIAL PRIMARY KEY,
    order_return_id BIGINT NOT NULL,
    order_item_id BIGINT NOT NULL,
    quantity INT NOT NULL CHECK (quantity > 0),
    restock_location_id BIGINT NULL,
    return_to_stock BOOLEAN DEFAULT TRUE,
    FOREIGN KEY (order_return_id) REFERENCES order_returns(id) ON DELETE CASCADE,
    FOREIGN KEY (order_item_id) REFERENCES order_items(id),
    FOREIGN KEY (restock_location_id) REFERENCES locations(id)
);
```

---

## 5. INVENTORY & MULTI-LOCATION (TỒN KHO THEO ĐỊA ĐIỂM CHUẨN SHOPIFY)

#### `locations` (Địa điểm kho / Chi nhánh cửa hàng)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID địa điểm |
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
| `id` | BIGSERIAL | PK | | ID |
| `location_id` | BIGINT | FK -> `locations(id)` ON DELETE CASCADE | | ID kho |
| `variant_id` | BIGINT | FK -> `product_variants(id)` ON DELETE CASCADE | | ID SKU |
| `on_hand` | INT | NOT NULL | 0 | Hàng vật lý thực tế trong kho |
| `committed` | INT | NOT NULL | 0 | Hàng đã có khách đặt, chờ xuất |
| `available` | INT | NOT NULL | 0 | Hàng khả dụng bán (`on_hand - committed`) |
| `incoming` | INT | NOT NULL | 0 | Hàng đang trên đường nhập về kho |
| *Ràng buộc* | UNIQUE (`location_id`, `variant_id`) | | | 1 SKU có 1 bản ghi tồn/kho |

#### `inventory_reservations` (Giữ chỗ tồn kho khi Checkout - Chống Overselling)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `checkout_id` | VARCHAR(64) | NOT NULL, INDEX | | ID phiên checkout giữ hàng |
| `location_id` | BIGINT | FK -> `locations(id)` ON DELETE CASCADE | | Kho tạm giữ hàng |
| `variant_id` | BIGINT | FK -> `product_variants(id)` ON DELETE CASCADE | | SKU giữ hàng |
| `quantity` | INT | NOT NULL | | Số lượng tạm giữ |
| `status` | VARCHAR(30) | NOT NULL | 'reserved' | Trạng thái: `reserved`, `committed`, `released` |
| `expires_at` | TIMESTAMP WITH TIME ZONE | NOT NULL | | Hạn giữ hàng (vd: sau 15p) |
| `created_at` | TIMESTAMP WITH TIME ZONE | NOT NULL | CURRENT_TIMESTAMP | Thời gian giữ chỗ |

#### `inventory_movements` (Sổ cái lịch sử biến động kho)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `location_id` | BIGINT | FK -> `locations(id)` ON DELETE CASCADE | | ID kho |
| `variant_id` | BIGINT | FK -> `product_variants(id)` ON DELETE CASCADE | | ID SKU |
| `quantity_delta`| INT | NOT NULL | | Biến động (+/-) |
| `balance_after` | INT | NOT NULL | | Số dư tồn sau biến động |
| `action_type` | VARCHAR(40) | NOT NULL | | `purchase_receive`, `order_commit`, `order_fulfill`, `return_restock`, `transfer_in`, `transfer_out`, `adjustment` |
| `reference_type`| VARCHAR(50) | NULL | NULL | Loại chứng từ (`Order`, `Transfer`, `PurchaseOrder`) |
| `reference_id` | VARCHAR(64) | NULL | NULL | ID chứng từ liên quan |
| `created_by` | BIGINT | NULL | NULL | Nhân viên thực hiện |
| `created_at` | TIMESTAMP WITH TIME ZONE | NOT NULL | CURRENT_TIMESTAMP | Thời gian ghi nhận |

#### `stock_transfers` & `stock_transfer_items` (Chuyển kho nội bộ)
```sql
CREATE TABLE stock_transfers (
    id BIGSERIAL PRIMARY KEY,
    transfer_number VARCHAR(50) UNIQUE NOT NULL, -- TRF-001
    from_location_id BIGINT NOT NULL,
    to_location_id BIGINT NOT NULL,
    status VARCHAR(30) DEFAULT 'draft', -- draft, in_transit, completed, cancelled
    shipped_at TIMESTAMP WITH TIME ZONE NULL,
    received_at TIMESTAMP WITH TIME ZONE NULL,
    created_by BIGINT NULL,
    created_at TIMESTAMP WITH TIME ZONE NULL,
    FOREIGN KEY (from_location_id) REFERENCES locations(id),
    FOREIGN KEY (to_location_id) REFERENCES locations(id)
);

CREATE TABLE stock_transfer_items (
    id BIGSERIAL PRIMARY KEY,
    stock_transfer_id BIGINT NOT NULL,
    variant_id BIGINT NOT NULL,
    quantity_sent INT NOT NULL,
    quantity_received INT NOT NULL DEFAULT 0,
    FOREIGN KEY (stock_transfer_id) REFERENCES stock_transfers(id) ON DELETE CASCADE,
    FOREIGN KEY (variant_id) REFERENCES product_variants(id)
);
```

---

## 6. ADVANCED PROMOTION ENGINE (ĐỘNG CƠ KHUYẾN MÃI)

#### `discounts` (Chương trình khuyến mãi)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `title` | VARCHAR(255) | NOT NULL | | Tên chương trình (`Mua 2 Tặng 1`, `Sale 20%`) |
| `type` | VARCHAR(30) | NOT NULL | | `percentage`, `fixed_amount`, `free_shipping`, `buy_x_get_y` |
| `value` | NUMERIC(14,2)| NOT NULL | 0.00 | Giá trị giảm (% hoặc số tiền) |
| `target_type` | VARCHAR(30) | NOT NULL | 'all_products' | `all_products`, `specific_collections`, `specific_products` |
| `min_requirement_type` | VARCHAR(30) | NOT NULL | 'none' | `none`, `min_subtotal`, `min_quantity` |
| `min_requirement_value`| NUMERIC(14,2)| NOT NULL | 0.00 | Giá trị đơn hoặc số lượng tối thiểu |
| `usage_limit_total` | INT | NULL | NULL | Giới hạn toàn chiến dịch |
| `usage_limit_per_customer` | INT | NULL | 1 | Giới hạn số lần/mỗi khách |
| `usage_count` | INT | NOT NULL | 0 | Số lượt đã áp dụng |
| `starts_at` | TIMESTAMP WITH TIME ZONE | NOT NULL | | Bắt đầu |
| `ends_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Kết thúc |
| `is_active` | BOOLEAN | NOT NULL | TRUE | Bật/Tắt |

#### `discount_codes` & Targets
```sql
CREATE TABLE discount_codes (
    id BIGSERIAL PRIMARY KEY,
    discount_id BIGINT NOT NULL,
    code VARCHAR(50) UNIQUE NOT NULL,
    usage_count INT NOT NULL DEFAULT 0,
    FOREIGN KEY (discount_id) REFERENCES discounts(id) ON DELETE CASCADE
);

CREATE TABLE discount_targets (
    id BIGSERIAL PRIMARY KEY,
    discount_id BIGINT NOT NULL,
    target_type VARCHAR(50) NOT NULL, -- "Product", "Collection", "CustomerSegment"
    target_id BIGINT NOT NULL,
    FOREIGN KEY (discount_id) REFERENCES discounts(id) ON DELETE CASCADE
);
```

---

## 7. INVOICING, NOTIFICATIONS & ANALYTICS

#### `invoices` & `invoice_items` (Hóa đơn bán hàng & Hóa đơn điện tử VAT)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `order_id` | BIGINT | FK -> `orders(id)` ON DELETE CASCADE | | ID đơn hàng |
| `invoice_number` | VARCHAR(50) | UNIQUE, NOT NULL | | Số hóa đơn VAT |
| `tax_code` | VARCHAR(50) | NULL | NULL | Mã số thuế công ty |
| `company_name` | VARCHAR(255) | NULL | NULL | Tên công ty xuất hóa đơn |
| `company_address`| VARCHAR(255) | NULL | NULL | Địa chỉ công ty |
| `subtotal` | NUMERIC(14,2)| NOT NULL | | Tổng tiền hàng trước thuế |
| `tax_amount` | NUMERIC(14,2)| NOT NULL | | Tiền thuế VAT |
| `total_amount` | NUMERIC(14,2)| NOT NULL | | Tổng tiền hóa đơn |
| `einvoice_status`| VARCHAR(30) | NOT NULL | 'pending' | `pending`, `issued`, `cancelled` (Viettel/Misa) |
| `einvoice_code` | VARCHAR(100)| NULL | NULL | Mã cơ quan thuế cấp |
| `issued_at` | TIMESTAMP WITH TIME ZONE | NULL | NULL | Thời điểm phát hành |

```sql
CREATE TABLE invoice_items (
    id BIGSERIAL PRIMARY KEY,
    invoice_id BIGINT NOT NULL,
    order_item_id BIGINT NOT NULL,
    product_name VARCHAR(255) NOT NULL,
    quantity INT NOT NULL,
    price NUMERIC(14,2) NOT NULL,
    tax_rate NUMERIC(5,2) NOT NULL DEFAULT 8.00, -- 0%, 5%, 8%, 10%
    tax_amount NUMERIC(14,2) NOT NULL,
    total NUMERIC(14,2) NOT NULL,
    FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE,
    FOREIGN KEY (order_item_id) REFERENCES order_items(id)
);
```

#### `notification_templates` & `notification_logs`
```sql
CREATE TABLE notification_templates (
    id BIGSERIAL PRIMARY KEY,
    event VARCHAR(50) NOT NULL,    -- "order.created", "order.shipping", "abandoned_cart"
    channel VARCHAR(30) NOT NULL,  -- 'email', 'sms', 'zalo_zns'
    template_code VARCHAR(100) NULL,
    content TEXT NOT NULL,
    is_active BOOLEAN DEFAULT TRUE,
    CONSTRAINT uq_event_channel UNIQUE (event, channel)
);

CREATE TABLE notification_logs (
    id BIGSERIAL PRIMARY KEY,
    channel VARCHAR(30) NOT NULL,
    recipient VARCHAR(255) NOT NULL,
    event VARCHAR(50) NOT NULL,
    status VARCHAR(30) NOT NULL, -- 'sent', 'failed'
    response_payload JSONB NULL,
    sent_at TIMESTAMP WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP
);
```

#### `analytics_events` (Tracking hành vi phễu chuyển đổi)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `session_id` | VARCHAR(128) | NOT NULL, INDEX | | Phiên duyệt web |
| `customer_id` | BIGINT | NULL, INDEX | NULL | ID khách hàng nếu đã login |
| `event_name` | VARCHAR(50) | NOT NULL, INDEX | | `product_view`, `search`, `add_to_cart`, `checkout_started`, `purchase` |
| `entity_type` | VARCHAR(50) | NULL | NULL | `Product`, `Collection`, `Order` |
| `entity_id` | BIGINT | NULL | NULL | ID của đối tượng |
| `properties` | JSONB | NULL | NULL | Dữ liệu: `{"search_query":"áo thun", "price":250000}` |
| `created_at` | TIMESTAMP WITH TIME ZONE | NOT NULL | CURRENT_TIMESTAMP | Thời điểm diễn ra event |

#### `audit_logs` (Nhật ký thao tác nhân viên nội bộ)
| Tên cột | Kiểu dữ liệu | Khóa / Ràng buộc | Mặc định | Mô tả |
|---|---|---|---|---|
| `id` | BIGSERIAL | PK | | ID |
| `staff_id` | BIGINT | NULL | NULL | Nhân viên thực hiện |
| `action` | VARCHAR(50) | NOT NULL | | `update_product_price`, `cancel_order`, `refund_order` |
| `auditable_type`| VARCHAR(100) | NOT NULL | | `ProductVariant`, `Order`, `Inventory` |
| `auditable_id` | BIGINT | NOT NULL | | ID bản ghi bị thay đổi |
| `old_values` | JSONB | NULL | NULL | Giá trị trước khi sửa |
| `new_values` | JSONB | NULL | NULL | Giá trị sau khi sửa |
| `ip_address` | VARCHAR(45) | NULL | NULL | IP nhân viên |
| `created_at` | TIMESTAMP WITH TIME ZONE | NOT NULL | CURRENT_TIMESTAMP | Thời gian thao tác |

---

# TỔNG KẾT HỆ THỐNG SCHEMA

1. **Central Database (`public` schema):** 10 bảng (Tenants, Domains, Users, User_Tenants, Plans, Subscriptions, Apps, App_Installations, Webhooks, Webhook_Deliveries).
2. **Tenant Database (`tenant_<id>` schema):** 43 bảng bao phủ trọn vẹn:
   - **Catalog, Media & Custom Fields:** `products`, `product_variants`, `attributes`, `attribute_values`, `variant_attribute_values`, `categories`, `collections`, `collection_rules`, `collection_products`, `media`, `product_images`, `metafield_definitions`, `metafields`, `seo_metadata`.
   - **CMS & Settings:** `pages`, `banners`, `settings`.
   - **Customers, CRM & Reviews:** `customers`, `customer_addresses`, `customer_segments`, `segment_rules`, `loyalty_transactions`, `reviews`.
   - **Cart & Checkout:** `carts`, `cart_items`, `checkouts`, `checkout_items`.
   - **Orders, Payment & Fulfillment:** `sales_channels`, `orders`, `order_items`, `order_transactions`, `fulfillments`, `fulfillment_items`, `shipment_tracking_events`, `refunds`, `order_returns`, `order_return_items`.
   - **Inventory (Shopify Multi-Location):** `locations`, `inventory_levels`, `inventory_reservations`, `inventory_movements`, `stock_transfers`, `stock_transfer_items`.
   - **Promotions & Growth:** `discounts`, `discount_codes`, `discount_targets`.
   - **Vietnam Ops & Analytics:** `invoices`, `invoice_items`, `notification_templates`, `notification_logs`, `analytics_events`, `audit_logs`.
