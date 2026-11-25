# Local dev trên Windows (Apache + Next.js + PostgreSQL qua tunnel PgBouncer)

Hướng dẫn cho thành viên mới dựng môi trường dev giống cấu hình hiện tại:

| Thành phần | Cổng / vị trí |
|---|---|
| PostgreSQL | trên VPS, truy cập qua SSH tunnel `127.0.0.1:6432` (PgBouncer) |
| Backend Laravel | Apache Laragon (mod_php) `http://localhost:8000` |
| Frontend Next.js | `http://localhost:3000`, storefront `http://<shop>.localhost:3000` |
| PgBouncer mode | `pool_mode = session` (bắt buộc) |

## 1. Yêu cầu

- PHP 8.3 (Laragon), Composer, Node.js 20+.
- OpenSSH Client của Windows (để mở tunnel DB).
- Quyền truy cập SSH vào VPS chứa PostgreSQL + PgBouncer.

## 2. Mở tunnel DB (cổng PgBouncer 6432)

Mỗi lần làm việc phải mở tunnel và giữ cửa sổ đó:

```powershell
ssh -N -o ExitOnForwardFailure=yes -o ServerAliveInterval=30 `
    -p 22 -L 6432:127.0.0.1:6432 <ssh-user>@<vps-host>
```

- Local `127.0.0.1:6432` → PgBouncer `6432` trên VPS.
- Nhập mật khẩu SSH khi được hỏi; script local bọc lệnh này trong `mo-tunnel-db.bat`.
- Kiểm tra cổng mở:

```powershell
Test-NetConnection 127.0.0.1 -Port 6432
```

Server phải cấu hình PgBouncer:

- `pool_mode = session` — transaction pooling làm mất `search_path` của tenancy (lỗi `relation "user_tenants"/"attributes" does not exist` khi request song song).
- `default_pool_size >= 2 x số request đồng thời` (mỗi request Laravel giữ 2 connection: central + tenant), ví dụ `default_pool_size = 120`, `reserve_pool_size = 30`, `max_client_conn = 300`, `query_wait_timeout = 15`.

## 3. Backend

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
```

Sửa `.env` cho khớp tunnel:

```dotenv
APP_URL=http://localhost:8000

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=6432
DB_DATABASE=<db-name>
DB_USERNAME=<db-user>
DB_PASSWORD=<db-password>
DB_SSLMODE=disable
TENANCY_TEMPLATE_CONNECTION=pgsql

TENANCY_ROOT_DOMAIN=localhost
TENANCY_PLATFORM_DOMAIN=platform.localhost
TENANCY_SCHEMA_CHECK=cached

QUEUE_CONNECTION=database
```

Lần đầu (DB đã có dữ liệu thì bỏ qua migrate):

```bash
php artisan migrate --force
php artisan tenants:migrate --force
php artisan storage:link
```

Chạy bằng **Apache Laragon** (đa luồng):

```powershell
& "C:\laragon\bin\apache\httpd-2.4.62-240904-win64-VS17\bin\httpd.exe" `
  -f "C:\laragon\bin\apache\httpd-2.4.62-240904-win64-VS17\conf\httpd.conf" -D FOREGROUND
```

Không dùng `php artisan serve` trên Windows: server 1 luồng, browser gọi nhiều API song song sẽ bị `ERR_CONNECTION_RESET`.

Kiểm tra:

```bash
curl.exe -fsS http://localhost:8000/up
php artisan test
```

## 4. Frontend

```bash
cd frontend
npm install
```

Tạo `.env.local` (mẫu đầy đủ ở `frontend/.env.example`):

```dotenv
NEXT_PUBLIC_ROOT_DOMAIN=localhost
NEXT_PUBLIC_PLATFORM_DOMAIN=platform.localhost
NEXT_PUBLIC_API_BASE_URL=http://localhost:8000/api
BACKEND_API_URL=http://127.0.0.1:8000/api
```

```bash
npm run dev
```

- Admin: `http://localhost:3000`
- Superadmin: `http://platform.localhost:3000`
- Storefront mẫu: `http://lshop.localhost:3000`

## 5. Thứ tự khởi động (giống `start-dev.bat` ở thư mục gốc workspace)

1. Dọn tiến trình cũ: listener cổng `6432`, `3000`, `8000`, `httpd.exe`, tunnel, `next dev`, cửa sổ log.
2. Mở tunnel DB cổng 6432, chờ tới khi kết nối được (tối đa ~30 giây).
3. Nếu cổng 8000 chưa mở: chạy Apache Laragon (fallback `php artisan serve` khi không có Laragon).
4. Chạy `npm run dev`.
5. Mở 2 cửa sổ log: Apache access log (từng request) và `backend/storage/logs/laravel.log` (lỗi/sự kiện).

Các bước 1–4 có thể làm tay theo mục 2–4; script chỉ tự động hoá và mở log.

## 6. Lỗi thường gặp

| Triệu chứng | Nguyên nhân / cách xử lý |
|---|---|
| `relation "user_tenants"/"attributes" does not exist` khi nhiều request | PgBouncer transaction pooling hoặc tunnel chưa mở. Kiểm tra `pool_mode = session`, cổng 6432. |
| Request song song treo tới `query_wait_timeout` | Pool PgBouncer quá nhỏ (`default_pool_size` < 2 × request đồng thời). |
| Next báo `module factory is not available` | Cache Turbopack cũ: dừng dev, xoá `frontend/.next`, chạy lại, hard reload browser. |
| `ERR_CONNECTION_RESET` khi tải trang | Đang dùng `php artisan serve` (1 luồng). Chuyển sang Apache Laragon. |
| API trả 401 hàng loạt | Token hết hạn hoặc sai `NEXT_PUBLIC_API_BASE_URL`; đăng nhập lại. |
