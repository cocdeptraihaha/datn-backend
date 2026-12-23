# Tenantify Backend

REST API **Laravel 13** cho nền tảng thương mại điện tử đa tenant Tenantify.

![Kiến trúc hệ thống Tenantify](docs/architecture.svg)

Frontend: [datn-frontend](https://github.com/cocdeptraihaha/datn-frontend)

## Kiến trúc

- Dữ liệu nền tảng nằm ở schema `public`; mỗi cửa hàng có schema riêng `tenant<id>`.
- Tenancy dùng `stancl/tenancy` trên PostgreSQL, resolve theo domain hoặc membership quản trị.
- Media lưu trên R2 (fallback disk `public`), email qua SMTP, cache/queue khuyến nghị Redis.
- Thanh toán hỗ trợ COD và SePay QR sandbox; runtime VNPay đã gỡ, đơn lịch sử vẫn đọc được qua xử lý phương thức chung.

## Công nghệ

- PHP `^8.3`, Laravel `^13.17`, Sanctum, `stancl/tenancy` 3.x và Predis.
- PostgreSQL có extension `pgvector` (`vector`) trong schema `public` cho embeddings.

## Tính năng chính

- Merchant: đăng ký OTP, tạo cửa hàng, gói cước, catalog, đơn hàng, COD, tồn kho và đổi trả.
- Thanh toán: COD hoặc SePay QR sandbox, xác minh IPN và đối soát giao dịch.
- Storefront: trang Puck đã publish, giỏ hàng, checkout, tra cứu đơn và khách đăng nhập OTP.
- Super Admin: quản trị tenant, domain, người dùng, gói cước, hóa đơn và giám sát nền tảng.
- Tác vụ nền: tenant pool, scheduler và queue worker.

## Cài đặt local

Yêu cầu PHP >= 8.3, Composer 2, PostgreSQL có pgvector và role có quyền tạo schema.

```bash
psql -U postgres -c "CREATE DATABASE tenantify;"
psql -U postgres -d tenantify -c "CREATE EXTENSION IF NOT EXISTS vector;"
composer install
cp .env.example .env
php artisan key:generate
```

Cập nhật `.env` cho PostgreSQL local (các giá trị khác giữ theo `.env.example`):

```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=tenantify
DB_USERNAME=postgres
DB_PASSWORD=<db-password>
TENANCY_TEMPLATE_CONNECTION=pgsql
CACHE_STORE=file
QUEUE_CONNECTION=database
MAIL_MAILER=log
```

Chạy migration, seed dữ liệu mới và nạp pool tenant trước khi khởi động các tiến trình:

```bash
php artisan migrate
php artisan db:seed
php artisan tenant-pool:replenish
# Mỗi lệnh dưới đây chạy ở một terminal riêng
php artisan queue:work
php artisan schedule:work
php artisan serve --host=127.0.0.1 --port=8000
```

- Role `postgres` có quyền tạo schema; dùng role khác cần cấp quyền tương ứng.
- Extension `vector` phải có trong schema `public` trước khi tenant được migrate.

## Kiểm thử

```bash
composer test
composer lint
```

- Test mặc định chạy trên SQLite `:memory:`.
- E2E trình duyệt nằm ở frontend với lệnh `npm run test:e2e`.

## Triển khai

- GitHub Actions chạy test và Pint trên push `main`, rồi deploy qua SSH khi được bật.
- Deploy cập nhật mã nguồn, dependency production, migration trung tâm/tenant và khởi động lại dịch vụ.
- Production cần Nginx, PHP-FPM, PostgreSQL/pgvector, queue worker và scheduler thường trực.
