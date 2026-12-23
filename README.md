# DATN Backend — REST API Laravel 13 cho nền tảng thương mại điện tử đa tenant

Backend Laravel 13 (PHP >=8.3) cung cấp REST API cho nền tảng SaaS thương mại điện tử nhiều tenant. Mỗi cửa hàng dùng schema PostgreSQL riêng `tenant<id>`; dữ liệu nền tảng (tenant, domain, user, gói cước, app, webhook, tài khoản khách) nằm ở schema `public`. Hệ thống dùng Sanctum bearer token, RBAC theo tenant/platform, `stancl/tenancy`, queue/scheduler, COD và SePay Bank Hub sandbox; VNPay chỉ còn callback cho đơn cũ.

![Kiến trúc MVC](docs/architecture.svg)

Liên kết: [Frontend README](https://github.com/cocdeptraihaha/datn-frontend) · `../docs/requirements/pham-vi.md` · `../Obsidian/00-Bat-dau/Bo-nho-agent.md`. Khi clone riêng repo này, xem [docs/AGENT_CONTEXT.md](docs/AGENT_CONTEXT.md). Các đường dẫn `../docs/...` và `../Obsidian/...` chỉ có trong workspace DATN.

## Bắt đầu đọc code

- [docs/READING_FLOWS.md](docs/READING_FLOWS.md) — sơ đồ kiến trúc, bản đồ controller/request/service và 7 luồng: tạo shop, phân quyền, sản phẩm, checkout, thanh toán, tồn kho, site builder; kèm 3 câu hỏi kiểm tra R7.
- [docs/GUIDE_DOC_CODE.md](docs/GUIDE_DOC_CODE.md) — lộ trình đọc request, tenancy, middleware, phân quyền và câu hỏi phản biện.
- [docs/database_schema.md](docs/database_schema.md) — schema `public` vs `tenant{id}` từ migration; [docs/MODEL_SCHEMA_MAP.md](docs/MODEL_SCHEMA_MAP.md) — bản đồ Model → bảng → connection/ngữ cảnh tenant.
- [docs/refactor-conventions.md](docs/refactor-conventions.md) — envelope `{data, meta}` và các payload phẳng.
- [docs/BACKEND_REFACTOR_MAP.md](docs/BACKEND_REFACTOR_MAP.md) — bảng đối chiếu **lịch sử** tại `42c45cd`, dùng để tra tên cũ → mới, không dùng làm đường dẫn hiện tại.

Ba câu hỏi R7 (câu trả lời đầy đủ kèm test ở [docs/READING_FLOWS.md §4](docs/READING_FLOWS.md)):

1. **Hạn mức sản phẩm được kiểm tra ở đâu?** [`QuotaService::enforce`](app/Services/Platform/QuotaService.php), gọi từ [`ProductService::create`](app/Services/Catalog/ProductService.php) khi `POST /api/admin/products` đi qua [`Merchant/ProductController::store`](app/Http/Controllers/Api/Merchant/ProductController.php); test [`SuperAdminDomainsTemplatesResourcesTest`](tests/Feature/SuperAdminDomainsTemplatesResourcesTest.php) và [`ProductAdminContractTest`](tests/Feature/Contract/ProductAdminContractTest.php).
2. **Điều gì ngăn hai lần đặt hàng trừ tồn hai lần?** [`CheckoutSubmissionService`](app/Services/Checkout/CheckoutSubmissionService.php) chặn lặp theo `checkout_submissions.scope_hash`; [`OrderPlacementService::place`](app/Services/Checkout/OrderPlacementService.php) gom đơn + giỏ + submission trong một transaction; [`InventoryService::reserve`](app/Services/Inventory/InventoryService.php) khóa `inventory_levels` bằng `lockForUpdate` trước khi tăng `committed`. Test: [`CheckoutCartFlowTest`](tests/Feature/CheckoutCartFlowTest.php), [`InventoryTruthTest`](tests/Feature/InventoryTruthTest.php), [`CheckoutQuoteStaleTest`](tests/Feature/Contract/CheckoutQuoteStaleTest.php).
3. **Vì sao bản nháp chưa hiển thị trên storefront?** [`SitePageService::saveDraft`](app/Services/SitePage/SitePageService.php) chỉ ghi `draft_data`/`draft_version`; chỉ `publish` mới ghi `published_data`/`published_title`/`published_version`; [`Storefront/SitePageController`](app/Http/Controllers/Api/Storefront/SitePageController.php) đọc qua `publishedPage()` nên trang chưa publish trả `404`. Test: [`SitePageApiTest`](tests/Feature/SitePageApiTest.php), [`PuckProductionValidationTest`](tests/Feature/PuckProductionValidationTest.php).

## Kiến trúc và yêu cầu

- **Central database (`public`)**: `Tenant`, `Domain`, `User`, `UserTenant`, `Plan`, `Subscription`, `App`, `AppInstallation`, `PlatformInvoice`, `BankHubConnection`, `PaymentNotification`, `CustomerAccount`.
- **Tenant database (schema `tenant<id>`)**: catalog, media, cart, checkout, order, inventory, customer, review, discount, fulfillment, invoice, return, site pages, webhooks, embeddings.
- **Tenancy**: `stancl/tenancy`, schema-per-tenant trên PostgreSQL. Tenant được resolve theo domain; admin API resolve theo membership của user.
- **Stack**: Laravel 13 (`laravel/framework` ^13.17; lock hiện tại 13.33.0), PHP >=8.3 (`composer.json` `^8.3`), Composer 2, Sanctum, Dompdf, `stancl/tenancy` 3.x, Predis.
- **Database**: PostgreSQL (CI dùng PostgreSQL 16 + pgvector). Trên PostgreSQL, extension **pgvector** (`vector`) phải được cài trong schema `public` trước khi chạy migration tenant vì `product_embeddings` dùng `public.vector(768)` và không tự tạo extension.
- **Khác**: Redis khuyến nghị cho cache/queue ở production; dev có thể dùng cache `file` và queue `database` (không có queue driver `file`). R2/S3 cho media, SMTP cho email.

## Mô hình host và cổng

| Host local (backend cổng `8000`) | Host domain thật | Vai trò / nhóm route |
|---|---|---|
| `localhost`, `127.0.0.1` | Domain gốc / `api.tenantify.id.vn` (`TENANCY_API_DOMAIN`) | Merchant auth, đăng ký/tạo cửa hàng, `/api/admin/*`, `/api/subscription/*`; storefront/customer khi kèm `X-Tenant-Host` |
| `platform.localhost` | `api.tenantify.id.vn` (host platform/API) | Platform auth (login/me/logout/password) và `/api/superadmin/*` |
| `bep-nha.localhost`, `goc-so.localhost` (hoặc `<shop>.localhost`) | `<shop>.tenantify.id.vn` | Storefront, giỏ hàng, checkout, customer account; không có admin/superadmin API |

- Frontend chạy cổng `3000`: `http://localhost:3000` (merchant/admin), `http://platform.localhost:3000` (superadmin), `http://bep-nha.localhost:3000` và `http://goc-so.localhost:3000` (storefront demo), hoặc `http://<shop>.localhost:3000`. Ở Local, browser gọi API `http://localhost:8000/api`; từ `platform.localhost` frontend đổi hostname loopback của API sang `platform.localhost:8000` để khớp host scope; storefront gửi `X-Tenant-Host`.
- Admin merchant chỉ chạy trên root host (hoặc host API). Tenant được chọn bằng header `X-Tenant-Id`; nếu thiếu, backend dùng membership đầu tiên của user.
- `GET /api/admin/access-context` trả role, permissions, store hiện tại và danh sách `stores` cho UI chọn cửa hàng.
- Tài khoản cần gói cước còn hiệu lực để tạo cửa hàng: `/api/subscription/*` (dùng thử 7 ngày hoặc 250.000 ₫/tháng); thiếu gói trả `402` kèm `code=subscription_required`.
- Sai host trả `404`; thiếu quyền trả `403`; chưa đăng nhập trả `401`.

## Cài đặt local với PostgreSQL (cô lập)

`.env.example` mặc định dùng `DB_CONNECTION=sqlite`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=database`, `MAIL_MAILER=smtp` (placeholder) và chưa có `TENANCY_TEMPLATE_CONNECTION`. Để chạy schema-per-tenant thật trên PostgreSQL:

1. Chuẩn bị PostgreSQL 16 (hoặc bản tương thích) có extension pgvector, tạo database và bật extension trong schema `public`:

```bash
psql -U postgres -c "CREATE DATABASE datn;"
psql -U postgres -d datn -c "CREATE EXTENSION IF NOT EXISTS vector;"
```

2. Cài dependency và tạo file env:

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
```

Trên Windows PowerShell dùng `Copy-Item .env.example .env` thay cho `cp`.

3. Sửa `.env` tối thiểu thành:

```dotenv
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=datn
DB_USERNAME=<db-user>
DB_PASSWORD=<db-password>
TENANCY_TEMPLATE_CONNECTION=pgsql

TENANCY_ROOT_DOMAIN=localhost
TENANCY_PLATFORM_DOMAIN=platform.localhost

CACHE_STORE=file
QUEUE_CONNECTION=database
SESSION_DRIVER=database
MAIL_MAILER=log
FRONTEND_URL=http://localhost:3000
FRONTEND_PORT=3000
```

Không ghi mật khẩu, khóa hay `APP_KEY` thật vào tài liệu; `php artisan key:generate` sinh `APP_KEY` cục bộ. Với SMTP thật, đổi `MAIL_MAILER=smtp` và điền `MAIL_*` theo môi trường.

4. Chạy migration, seed tùy chọn và tạo tenant pool:

```bash
php artisan migrate
# Tùy chọn cho local: tạo gói Starter + superadmin mẫu trong DatabaseSeeder.php;
# đổi mật khẩu trước khi dùng chung hoặc chỉ dùng trong môi trường cô lập.
php artisan db:seed
php artisan tenant-pool:replenish
php artisan queue:work --stop-when-empty
```

Tenant mới được tạo qua pipeline `TenantCreated` (`CreateDatabase` + `MigrateDatabase` + seed trang mẫu/sản phẩm mẫu) nên cần PostgreSQL + pgvector sẵn sàng. Với tenant đã tồn tại sau khi đổi migration, chạy `php artisan tenants:migrate`.

5. Chạy API (và các process nền ở terminal riêng):

```bash
php artisan serve --host=127.0.0.1 --port=8000
php artisan queue:work
php artisan schedule:work
```

`composer dev` chạy `php artisan dev`: `php artisan serve`, `php artisan queue:listen`, scheduler `php artisan schedule:work` (đăng ký trong `AppServiceProvider`) và log viewer khi môi trường hỗ trợ. Trên Windows, `artisan dev` dùng `concurrently` qua Node.

Trên Windows, `php artisan serve` dùng PHP built-in server chỉ một luồng: khi frontend gọi nhiều API đồng thời, một số request bị reset (`net::ERR_CONNECTION_RESET`, axios báo `Network Error`). Dùng Apache của Laragon (mod_php đa luồng, `DocumentRoot` trỏ `backend/public`, cổng 8000) hoặc web server đa luồng khác cho môi trường dev.

Hiệu năng dev: bật OPcache trong `php.ini` của PHP đang chạy Apache (`zend_extension=opcache`, `opcache.enable=1`, `validate_timestamps=1`) để giảm khoảng 250ms/request. Có thể đặt `SANCTUM_LAST_USED_AT=false` để bỏ UPDATE `last_used_at` trên mỗi request có token (đánh đổi: không còn thời điểm dùng token gần nhất); mặc định là bật. Kiểm tra schema tenant tồn tại chỉ chạy ở env `local` theo `TENANCY_SCHEMA_CHECK` (`cached` mặc định — kiểm tra một lần rồi nhớ 30 phút/tenant, `always`, `never`).

## Demo hai cửa hàng Bếp Nhà / Góc Số và COD

### Bộ demo đầy đủ, cô lập bằng SQLite

`demo:seed` tạo bộ demo local hai cửa hàng **Bếp Nhà** (`bep-nha`) và **Góc Số** (`goc-so`) trong thư mục SQLite riêng, không đụng database đang cấu hình. Command từ chối chạy ngoài `APP_ENV=local|testing`, từ chối khi driver không phải `sqlite`, không gọi mạng/SMTP/payment provider/webhook, và không xóa dữ liệu. Mật khẩu demo lấy từ `DATN_DEMO_PASSWORD` (12–72 ký tự) hoặc prompt ẩn, không được in ra hay lưu vào tài liệu.

```powershell
$env:APP_ENV = 'local'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = ':memory:'
$env:DB_URL = '(null)'
$env:TENANCY_TEMPLATE_CONNECTION = 'sqlite'
$env:APP_URL = 'http://localhost:8000'
# Không đặt DATN_DEMO_PASSWORD để demo:seed hỏi mật khẩu ẩn.
php artisan demo:seed --database-directory=storage/app/demo-platform

# Chạy backend trên bộ SQLite vừa seed; frontend chạy cổng 3000 gọi API cổng 8000.
$env:DB_DATABASE = (Resolve-Path ./storage/app/demo-platform/central.sqlite).Path
$env:TENANCY_ROOT_DOMAIN = 'localhost'
$env:TENANCY_PLATFORM_DOMAIN = 'platform.localhost'
$env:MAIL_MAILER = 'log'
$env:CACHE_STORE = 'file'
$env:QUEUE_CONNECTION = 'sync'
php artisan serve --host=127.0.0.1 --port=8000
```

Kết quả (chi tiết đầy đủ ở [docs/demo-data.md](docs/demo-data.md)):

- Sinh `central.sqlite`, `tenant-bep-nha.sqlite`, `tenant-goc-so.sqlite` dưới `storage/app/demo-platform` (hoặc `--database-directory`); hai tenant `active` với domain `bep-nha.localhost` và `goc-so.localhost`.
- Central fixtures: gói, user/owner/admin/staff, lời mời, subscription, hóa đơn SaaS, tài khoản khách; mỗi shop có 20 sản phẩm catalog demo (cộng sản phẩm mẫu), 2 location, 12 khách, 60 đơn lịch sử, đánh giá, ưu đãi, đổi trả, giỏ, báo giá; bao gồm chứng từ COD (thu/đối soát) và chứng từ Bank Hub `is_sandbox=true`.
- Mọi email/OTP trong demo đi qua mailer `log` vào workspace tạm/cục bộ; không có credential thật. Ma trận đăng nhập và cách chạy backend/frontend với bộ demo nằm trong [docs/demo-data.md](docs/demo-data.md).
- Chạy frontend ở cổng `3000` gọi API backend ở cổng `8000` (`http://localhost:8000/api`), rồi mở `http://bep-nha.localhost:3000` và `http://goc-so.localhost:3000`: catalog, giỏ, đơn và đăng nhập khách tách biệt theo từng tenant. Khách guest/customer có thể đặt COD; merchant xem đơn, cập nhật trạng thái, ghi nhận COD khách trả và shop thực nhận theo quyền. Không dùng bộ demo này để thay thế kiểm chứng schema-per-tenant trên PostgreSQL.

Luồng COD dùng `POST /api/checkout/quote` rồi `POST /api/checkout` với `payment_method=cod` (giá trị mới chỉ nhận `cod` hoặc `banking`; `vnpay` chỉ còn trong đơn cũ). Test liên quan: [`CheckoutCartFlowTest`](tests/Feature/CheckoutCartFlowTest.php), [`OrderLifecycleAndCodTest`](tests/Feature/OrderLifecycleAndCodTest.php), [`OrderRefundAndCodSettlementTest`](tests/Feature/OrderRefundAndCodSettlementTest.php), [`FullDemoTenantSeederTest`](tests/Feature/FullDemoTenantSeederTest.php), [`HostSeparationTest`](tests/Feature/HostSeparationTest.php), [`TenantDatabaseIsolationTest`](tests/Feature/TenantDatabaseIsolationTest.php).

### Seed catalog và dữ liệu mẫu cho một tenant đã có

Các tenant đã tồn tại có thể seed dữ liệu mẫu:

```bash
php artisan tenants:seed --class=TenantSitePageSeeder --tenants=<tenant-id>
php artisan tenants:seed --class=TenantSampleStoreSeeder --tenants=<tenant-id>
```

Command opt-in `demo-catalog:seed` mỗi lần nhận đúng một tenant và một profile:

```bash
php artisan demo-catalog:seed <tenant-id> bep-nha
php artisan demo-catalog:seed <tenant-id> goc-so
```

- Dữ liệu đọc từ `database/seeders/data/demo-catalog.json`: mỗi profile đúng 20 sản phẩm, mỗi sản phẩm 1–2 variant với giá VND, giá so sánh và tồn kho. Chi tiết dữ liệu demo ở [docs/demo-data.md](docs/demo-data.md).
- Biến thể của cùng một sản phẩm dùng chung chiều hiển thị `Phiên bản` để storefront chọn được mọi lựa chọn thay thế; JSON `key` chỉ dùng cho SKU ổn định.
- Chạy lại an toàn: slug sản phẩm/danh mục có tiền tố `demo-<profile>-`, SKU có tiền tố `DEMO-<PROFILE>-`; dòng đã tồn tại được giữ nguyên nên không ghi đè chỉnh tay, và sản phẩm khác của shop không bị chạm tới.
- Toàn bộ ghi nằm trong một transaction của schema tenant. `base_price` lấy giá thấp nhất của variant; variant tồn kho 0 hiển thị "Hết hàng"/"Tạm hết hàng" theo storefront.
- Ảnh demo: `public/demo-media/<profile>.png` được đăng ký một lần trong thư viện media; chỉ sản phẩm đại diện được gắn thumbnail (`bo-noi-gang-trang-men-3-mon` cho Bếp Nhà, `gia-do-dien-thoai-nhom-de-ban` cho Góc Số). Sản phẩm khác dùng trạng thái trống "Chưa có ảnh" của `ProductCard`.
- Từ chối chạy khi `APP_ENV=production` và yêu cầu tenant đã tồn tại. Seed tự động của tenant pool (`TenantSampleStoreSeeder`) giữ nguyên.
- Nội dung sản phẩm tham khảo từ Our Place, NUDIENT, Mous và Inspire Uplift.

## Cấu hình chính

| Biến | Ý nghĩa | Mặc định trong `.env.example` |
|---|---|---|
| `DB_CONNECTION` / `DB_HOST` / `DB_PORT` / `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | Kết nối PostgreSQL local/production | `sqlite` |
| `TENANCY_TEMPLATE_CONNECTION` | Connection template cho tenant; đặt `pgsql` khi dùng PostgreSQL | không có trong `.env.example`; đặt `pgsql` |
| `TENANCY_ROOT_DOMAIN` | Domain gốc cho merchant admin/auth | `localhost` |
| `TENANCY_PLATFORM_DOMAIN` | Domain superadmin API (platform host) | `platform.localhost` |
| `TENANCY_API_DOMAIN` | Host API riêng (ví dụ `api.example.com`) dùng cho admin/auth/platform; rỗng thì giữ hành vi cũ | rỗng |
| `TRUSTED_PROXIES` | Danh sách IP/CIDR proxy tin cậy cho `X-Forwarded-*` (ví dụ `127.0.0.1` cho cloudflared) | rỗng |
| `CORS_ALLOWED_ORIGINS` | Danh sách origin trình duyệt được phép gọi API | `*` |
| `TENANT_POOL_MAX` | Số tenant mẫu tối đa | `10` |
| `TENANT_POOL_MIN` | Ngưỡng bù pool giờ cao điểm | `3` |
| `TENANT_POOL_OFFPEAK_START` / `_END` | Khung giờ thấp điểm (giờ Việt Nam) | `1` / `5` |
| `TENANT_POOL_TIMEZONE` | Timezone tính giờ thấp điểm | `Asia/Ho_Chi_Minh` |
| `TENANT_POOL_STALE_MINUTES` | Tuổi tối đa của tenant `provisioning` | `60` |
| `CACHE_STORE` | Cache store; dev có thể dùng `file`, production dùng Redis | `redis` |
| `QUEUE_CONNECTION` | Queue driver; dev dùng `database` (hoặc `sync` khi test nhanh) | `database` |
| `R2_ACCESS_KEY_ID` / `R2_SECRET_ACCESS_KEY` | Credentials R2 API token, scope đúng bucket | rỗng |
| `R2_BUCKET` | Bucket chứa media | rỗng |
| `R2_ENDPOINT` | `https://<account_id>.r2.cloudflarestorage.com` | rỗng |
| `R2_PUBLIC_URL` | URL public của bucket (`r2.dev` cho dev, custom domain cho production) | rỗng |
| `SEPAY_BANK_HUB_ENABLED`, `SEPAY_CLIENT_ID`, `SEPAY_CLIENT_SECRET`, `SEPAY_BANK_HUB_IPN_KEY` | Cấu hình SePay Bank Hub sandbox | `false` / rỗng |
| `SEPAY_BANK_HUB_SIMULATION_ENABLED` | Bật nút/route mô phỏng Bank Hub sandbox | `false` |
| `CUSTOMER_OTP_LOG` | Chỉ dùng cho E2E: ghi OTP khách vào log | `false` |
| `SANCTUM_LAST_USED_AT` | Ghi `last_used_at` cho mỗi request có token | `true` |
| `TENANCY_SCHEMA_CHECK` | Kiểm tra schema tenant ở env `local`: `cached`, `always`, `never` | `cached` |

## Tạo cửa hàng và tenant pool

- Pool tenant được tạo trước với trạng thái `provisioning` → `pool`; khi user tạo cửa hàng, backend claim tenant `pool` cũ nhất trong transaction, gán domain + owner.
- Tenant mới được tạo schema + migrate + seed sẵn 1 sản phẩm mẫu (kèm 2 variant, media, thumbnail) và 6 trang Puck mặc định qua pipeline `TenantCreated`.
- `php artisan tenant-pool:replenish` chạy mỗi phút:
  - Giờ cao điểm: bù khi còn dưới `TENANT_POOL_MIN`.
  - 01:00–05:00 `Asia/Ho_Chi_Minh`: bù tới `TENANT_POOL_MAX`.
- `FillTenantPool` là queue job unique, không chạy chồng lấn.
- Pool rỗng: `POST /api/auth/stores` fallback tạo tenant đồng bộ.
- Tenant ID pool giữ nguyên sau khi claim; slug user nhập chỉ dùng làm domain.
- Chi tiết luồng code: [docs/READING_FLOWS.md §3.1](docs/READING_FLOWS.md).

## Xác thực và phân quyền

- Merchant: `POST /api/auth/register` trên host admin (root hoặc host API); `POST /api/auth/login` trên host auth (root, platform hoặc host API). Superadmin đăng nhập bằng cùng route trên platform/API host, sau đó gọi `/api/superadmin/*`.
- Sanctum bearer token; token lưu ở client, gửi bằng `Authorization: Bearer <token>`.
- Role tenant: `owner`, `admin`, `staff`. Quyền chi tiết trong `config/tenant_permissions.php`; owner/admin có `*`.
- Customer auth/account là API riêng trên tenant host:
  - Danh tính khách hàng là **central** (`customer_accounts`) dùng chung mọi shop; đăng nhập **không mật khẩu** bằng OTP 6 số gửi email (`POST /api/customer/otp/request`, `POST /api/customer/otp/verify`); hồ sơ khách là **tenant** (`customers.customer_account_id`).
  - Email chưa có tài khoản được tạo `CustomerAccount` tự động ở lần xác minh OTP đầu tiên; mật khẩu ngẫu nhiên không dùng để đăng nhập.
  - OTP lưu hash ở bảng central `customer_email_otps`, hạn 10 phút, dùng một lần, tối đa 5 lần nhập sai; rate limit 3 lần gửi/phút và 10 lần xác minh/phút theo email + IP.
  - Token khách do `CustomerAccount` cấp, mang ability `customer` và `tenant:<id>`; middleware `customer.auth` chỉ chấp nhận token đúng tenant hiện tại. Token shop A không dùng được ở shop B.
  - Mỗi shop có phiên riêng; đăng xuất shop này không ảnh hưởng shop khác. `POST /api/customer/logout-all` thu hồi mọi phiên.
  - Middleware `token.actor` chặn customer token vào API merchant/superadmin và ngược lại.
  - Không tự "nhận" bản ghi `customers` cũ chưa liên kết theo email (tránh chiếm tài khoản); khách cũ tiếp tục đặt đơn guest.
  - Không còn SSO qua root host và không còn đăng nhập/quên mật khẩu bằng mật khẩu ở storefront.

## Nhóm API

| Prefix | Host | Mô tả |
|---|---|---|
| `/api/auth/*` | host auth (root/platform/API); register + stores trên host admin (root/API) | Đăng ký, đăng nhập, `me`, logout, tạo/quản lý cửa hàng |
| `/api/auth/password/*` | host auth (root/platform/API) | `forgot` / `reset` mật khẩu merchant qua email |
| `/api/subscription/*` | host admin (root/API) | Gói, dùng thử, đăng ký, hóa đơn SaaS của merchant |
| `/api/admin/*` | host admin (root/API) | Merchant admin: dashboard, catalog, order, COD/refund/reconciliation, inventory, customer, review, discount, fulfillment, invoice, return, site pages, staff, media, support tickets, payment report |
| `/api/admin/payments/sepay-bank-hub/*` | host admin (root/API), owner | Chủ shop liên kết tài khoản ngân hàng sandbox |
| `/api/superadmin/*` | host platform (platform/API) | Tenant, domain, plan, subscription, invoice, user/RBAC/security, template/component, payment monitoring, support, announcement, audit, settings, health, resource, flag, analytics, backup, support access, coupon, app |
| `/api/tenant-info`, `/api/shop-info`, `/api/storefront-status`, `/api/products`, `/api/categories` | tenant | Storefront public |
| `/api/products/{identifier}`, `/api/products/{identifier}/reviews`, `/api/categories` | tenant | Chi tiết/đánh giá sản phẩm, danh mục |
| `/api/site-pages/{slug}`, `/api/product-layout/{identifier}`, `/api/storefront-theme` | tenant | Trang/bố cục/giao diện Puck đã publish |
| `/api/cart/*`, `/api/checkout`, `/api/checkout/quote`, `/api/orders/*` | tenant | Giỏ hàng, báo giá, checkout COD/SePay QR, tra cứu đơn; callback VNPay cho đơn cũ |
| `/api/checkout/sepay-bank-hub`, `/api/checkout/sepay-bank-hub/status` | tenant | Điều kiện hiển thị SePay QR và trạng thái thanh toán theo token của đơn |
| `/api/checkout/sepay-bank-hub/simulate` | tenant | Mô phỏng sandbox khi `SEPAY_BANK_HUB_SIMULATION_ENABLED=true` (trả `202`; chỉ IPN mới đánh dấu `paid`) |
| `/api/checkout/vnpay-callback` (GET/POST) | tenant | Callback tương thích cho đơn VNPay cũ; không tạo đơn VNPay mới |
| `/api/webhooks/sepay-bank-hub` | route công khai | Nhận IPN báo giao dịch từ SePay Bank Hub sandbox |
| `/api/webhooks/sepay-saas` | host auth | Webhook thanh toán SaaS sandbox, tách khỏi thanh toán đơn của tenant |
| `/api/customer/*` | tenant | OTP login không mật khẩu (`otp/request`, `otp/verify`), `me`, logout, logout-all, đơn hàng, địa chỉ mặc định, hồ sơ, gửi review, receipt, payment resume/notices |

Route definitions:

- `routes/api.php`: webhook, auth, subscription, admin, superadmin, app install.
- `routes/admin.php`: merchant admin routes (được load từ `routes/api.php`).
- `routes/tenant.php`: storefront và customer routes.

Controller/Request/Service được tổ chức theo người gọi (`Merchant`, `Storefront`, `SuperAdmin`, `Tenant`) và nghiệp vụ (`Catalog`, `SitePage`, `Payment`, `Inventory`, `Returns`, ...); xem [docs/READING_FLOWS.md §2](docs/READING_FLOWS.md).

### Định dạng response

Mọi endpoint resource trả envelope `{ data, meta }`: `data` là list hoặc entity,
`meta` chứa phân trang và các thông tin phụ (`tenant`, `status_counts`,
`locations`, `summary`, `payment_url`, `token`, `session_id`, ...).
Một số payload **giao thức** giữ phẳng (webhook, VNPay callback, 409 conflict,
`customer/otp/verify`) — xem chi tiết và luật viết Resource trong
[`docs/refactor-conventions.md`](docs/refactor-conventions.md).

## SePay Bank Hub sandbox và VNPay legacy

- Checkout mới nhận `cod` hoặc `banking` (SePay QR); COD là luồng độc lập theo phạm vi PV-04. Callback VNPay vẫn phục vụ đơn cũ; không tạo đơn VNPay mới.
- Cấu hình sandbox: `SEPAY_BANK_HUB_ENABLED`, `SEPAY_CLIENT_ID`, `SEPAY_CLIENT_SECRET`, `SEPAY_BANK_HUB_IPN_KEY`; mặc định `SEPAY_BANK_HUB_ENABLED=false`.
- `SEPAY_BANK_HUB_SIMULATION_ENABLED=false` mặc định. Đặt `true` (bất kỳ môi trường, kèm cấu hình Bank Hub sandbox) để bật nút/route mô phỏng `POST /api/checkout/sepay-bank-hub/simulate`. Route vẫn chỉ hoạt động với base URL sandbox và Bank Hub đang bật. Route trả `202`; chỉ IPN provider mới đánh dấu đơn `paid`.
- `GET /api/checkout/sepay-bank-hub` kiểm tra điều kiện hiển thị QR; `GET /api/checkout/sepay-bank-hub/status` trả thêm `can_simulate` khi đơn đang `pending`, phương thức `banking` và tài khoản nhận hiện tại còn khớp snapshot của đơn.
- IPN công khai `POST /api/webhooks/sepay-bank-hub` xác minh khóa IPN; merchant owner liên kết tài khoản nhận tại `/api/admin/payments/sepay-bank-hub/*`. Thanh toán SaaS sandbox dùng `/api/webhooks/sepay-saas` và `/api/superadmin/billing/sepay-sandbox/events`, tách khỏi tài khoản/đơn của tenant.
- VNPay legacy: biến `VNP_TMN_CODE`, `VNP_HASH_SECRET`, `VNP_URL`, `VNP_RETURN_URL` trong `.env.example` phục vụ callback `/api/checkout/vnpay-callback` cho đơn cũ; không có luồng tạo đơn mới qua VNPay.
- Test Bank Hub dùng `Http::fake`, không gọi provider thật: [`BankHubCheckoutTest`](tests/Feature/BankHubCheckoutTest.php), [`PaymentExpiryAndResumeTest`](tests/Feature/PaymentExpiryAndResumeTest.php), [`LegacyVnpayCallbackTest`](tests/Feature/LegacyVnpayCallbackTest.php).

## Media

- Admin API: `GET /api/admin/media` (paginator, `search` theo `alt_text`/`path`, `per_page` tối đa 100, mặc định 20), `POST /api/admin/media` (multipart `file`, `alt_text`), `PUT /api/admin/media/{id}` (sửa `alt_text`), `DELETE /api/admin/media/{id}`.
- Ảnh sản phẩm (nhiều ảnh/SP): `POST /api/admin/products/{id}/images` (gán `media_id`, `variant_id`, `is_thumbnail`, `sort_order`), `PATCH /api/admin/products/{id}/images/{imageId}` (đặt ảnh chính/sort), `DELETE /api/admin/products/{id}/images/{imageId}` (xóa liên kết; ảnh chính tự chuyển sang ảnh kế tiếp).
- Ảnh danh mục: `categories.media_id`, chỉ danh mục gốc (`parent_id = null`) được nhận ảnh; admin gửi `media_id` khi tạo/sửa, public API trả `media`.
- Review nhiều ảnh: `POST /api/customer/products/{identifier}/reviews` nhận multipart `images[]` (tối đa 5); bảng `review_images`; admin review trả `images.media`.
- Đổi trả có ảnh: `POST /api/admin/orders/{orderId}/returns` nhận `image_media_ids[]` (tối đa 5); response/order show trả `images` với URL media.
- File lưu disk `r2` tại `tenants/{tenant_id}/media/YYYY/MM`, URL lấy từ `R2_PUBLIC_URL`, header `Cache-Control: public, max-age=31536000, immutable`. Không cấu hình `R2_BUCKET` thì fallback disk `public`.
- Xóa media bị chặn khi ảnh đang được `product_images` hoặc draft/published của `site_pages` tham chiếu.
- `r2.dev` chỉ dùng dev (rate-limit, không cache rule); production gắn custom domain cho bucket.
- Tenant cũ phải chạy `php artisan tenants:migrate` để có `categories.media_id`, bảng `review_images`, `order_returns.image_media_ids`.

## Puck site pages

- Tenant migration/model `site_pages` tách draft/published JSON, version, `published_title`, thời điểm publish; bảng `site_page_versions` lưu snapshot đã publish.
- Admin API: `GET /api/admin/site-pages`, `GET /api/admin/site-pages/{slug}`, `PUT /api/admin/site-pages/{slug}/draft`, `POST /api/admin/site-pages/{slug}/publish` (quyền `site_pages.manage`), cùng `POST .../versions/{version}/restore` và `GET .../{slug}/versions`.
- Public API chỉ trả bản đã publish; media URL được resolve từ bảng `media` của tenant, không nhận URL tùy ý từ client.
- Autosave dùng `expected_version`; version cũ trả `409` kèm `current_version`.
- Seeder mặc định: home, about, contact, shipping-policy, return-policy, privacy-policy.
- Code: [Merchant/SitePageAdminController](app/Http/Controllers/Api/Merchant/SitePageAdminController.php), [Storefront/SitePageController](app/Http/Controllers/Api/Storefront/SitePageController.php), [SitePageService](app/Services/SitePage/SitePageService.php), [SitePageValidator](app/Services/SitePage/SitePageValidator.php); chi tiết luồng ở [docs/READING_FLOWS.md §3.7](docs/READING_FLOWS.md).

## Background jobs và scheduler

- Jobs: `SeedTenantSitePages` (seed 6 trang sau migrate tenant), `SeedTenantSampleStore` (sản phẩm mẫu), `FillTenantPool` (bù pool), `DispatchWebhookJob` (gửi webhook tenant), `GenerateProductEmbedding` (queue embeddings cho tìm kiếm).
- `routes/console.php` lên lịch: `tenant-pool:replenish` mỗi phút, `subscriptions:process` hằng ngày 01:00, `announcements:publish-due` mỗi phút, `tenants:lift-expired-suspensions` mỗi phút, `metrics:aggregate-daily` hằng ngày 00:15, `payments:expire-bank-hub` mỗi phút.
- Tìm kiếm hybrid dùng `SEMANTIC_SEARCH_ENABLED=false` mặc định, command `search:reindex --tenant|--all [--force] [--dry-run]`; runbook ở [docs/search-operations.md](docs/search-operations.md) và [docs/search-benchmark.md](docs/search-benchmark.md).

Production cần chạy queue worker thường trực và cron:

```cron
* * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
```

## Email (SMTP)

Mail được **queue** khi dùng queue driver database (`QUEUE_CONNECTION=database`), nên phải chạy `php artisan queue:work` thì mail mới gửi; local dùng `MAIL_MAILER=log` để đọc mail/OTP trong log. Cấu hình `.env` cho SMTP thật:

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=<smtp-host>
MAIL_PORT=587
MAIL_USERNAME=<smtp-user>
MAIL_PASSWORD=<smtp-password>
MAIL_FROM_ADDRESS=<from-address>
MAIL_FROM_NAME="DATN"

FRONTEND_URL=http://localhost:3000
FRONTEND_PORT=3000
```

- `POST /api/auth/password/forgot|reset`: merchant/superadmin; liên kết trỏ `FRONTEND_URL/auth/reset-password`; reset thu hồi token cũ.
- `POST /api/customer/otp/request|verify`: khách tại tenant host; gửi mã 6 số qua email, không dùng mật khẩu. Mã lưu hash central, hạn 10 phút, dùng một lần.
- Checkout có `customer_email` sẽ queue `OrderConfirmationMail`; lỗi SMTP chỉ log, không chặn đơn.
- Superadmin dùng cùng luồng `POST /api/auth/password/forgot|reset` (broker `users`) trên platform host.

## Kiểm thử

```bash
cd backend
composer test      # config:clear + php artisan test (SQLite in-memory theo phpunit.xml)
composer lint      # pint --test app bootstrap/app.php bootstrap/providers.php config database routes tests
php artisan test
vendor/bin/pint --test
```

- Test mặc định dùng SQLite `:memory:`; không chứng minh đầy đủ PostgreSQL schema/`search_path` và `product_embeddings` (pgvector).
- E2E thật ở frontend: `npm run test:e2e` chạy bộ hợp nhất cô lập (Apache + SQLite tạm) gồm 8 miền nghiệp vụ: đăng ký tenant bằng OTP, đăng nhập/chặn theo vai trò, cách ly dữ liệu khác tenant, CRUD sản phẩm và storefront, giỏ hàng COD và hoàn tất đơn, thanh toán QR từ chờ sang đã xác nhận (mô phỏng lớp thanh toán SePay), biên tập nháp/xuất bản Puck, và tạm khóa/khôi phục cửa hàng. Bộ này đọc OTP đăng ký merchant từ log Laravel trong workspace tạm; `CUSTOMER_OTP_LOG=true` chỉ dùng cho test/local và **tuyệt đối không bật ở production** vì log chứa mã đăng nhập.
- Chạy full suite trên PostgreSQL bằng **schema riêng** (không dùng bảng thật; `RefreshDatabase` chỉ wipe schema hiện tại):

```bash
DB_CONNECTION=pgsql DB_SCHEMA=<test-schema> TENANCY_TEMPLATE_CONNECTION=pgsql \
DB_HOST=<db-host> DB_PORT=<db-port> DB_DATABASE=<db-name> \
DB_USERNAME=<db-user> DB_PASSWORD=<db-password> \
PGCONNECT_TIMEOUT=5 PGOPTIONS='-c statement_timeout=10000 -c lock_timeout=5000' \
php artisan test
```

Cần tạo schema trước (`CREATE SCHEMA <test-schema>`) và database có extension `vector` trong `public`; biến shell ghi đè `phpunit.xml` và `.env.testing`.

- Kiểm tra cách ly `site_pages` trên PostgreSQL thật (cấu hình `pgsql`):

```bash
php artisan site-pages:verify-isolation
```

- Các test PostgreSQL/pgvector chuyên biệt: `tests/Feature/Payments/PaymentPostgresTest.php` (bật bằng `PAYMENT_PG_TEST=1`), `tests/Feature/Search/PostgresVectorTest.php` (`SEARCH_PG_TEST=1`), `tests/Feature/SuperAdminPostgresIsolationTest.php` (`TENANTIFY_PG_ISOLATION=1`); workflows tương ứng dùng database tạm và dọn sau khi chạy.
- Không gọi payment gateway thật trong test; test Bank Hub dùng `Http::fake`, checkout test dùng COD.
- Test tạo dữ liệu cô lập, không dùng database thật. Chi tiết luồng/test: [docs/READING_FLOWS.md](docs/READING_FLOWS.md), [docs/GUIDE_DOC_CODE.md](docs/GUIDE_DOC_CODE.md).

## CI/CD và triển khai

Các workflow hiện có trong `.github/workflows/`:

| Workflow | Kích hoạt | Việc chạy |
|---|---|---|
| `deploy.yml` — Deploy backend | Push `main`; `workflow_dispatch` với `mode=check` (mặc định) hoặc `mode=deploy` | Job `test` (PHP 8.3, SQLite theo `phpunit.xml`, `php artisan test`, `composer lint`) chạy khi push hoặc manual deploy. Job `deploy` cần `test`, chạy khi manual `deploy` hoặc push `main` và repository variable `VPS_AUTO_DEPLOY == 'true'`; SSH fast-forward đúng commit đã test, `composer install --no-dev`, `migrate --force`, `tenants:migrate --force`, `optimize`, `queue:restart`, reload PHP-FPM, healthcheck tùy chọn. Job `check` chỉ đọc trạng thái VPS, không đổi app. |
| `search-postgres.yml` — Search PostgreSQL pgvector integration | Push nhánh `qa/search-postgres`; `workflow_dispatch` | Service `pgvector/pgvector:pg16`: chạy `PostgresVectorTest`; job `superadmin-postgres-isolation` cài PostgreSQL 16 + pgvector trên `ubuntu-24.04`, chạy `SuperAdminPostgresIsolationTest` không skip và kiểm tra dọn cluster tạm. |
| `payment-postgres.yml` — Payment PostgreSQL integration | Push nhánh `qa/payment-postgres`; `workflow_dispatch` | Service `pgvector/pgvector:pg16`: chạy `PaymentPostgresTest.php` trên database tạm `datn_payment_test`, bật extension `vector`, xóa database sau khi chạy. |
| `payment-sandbox.yml` — Payment sandbox operations | Chỉ `workflow_dispatch` trên `main` | Thao tác tay `status`, `ipn-setup`, `ipn-remove`, `timer-install`, `timer-remove` qua SSH bằng script `scripts/payment-ops/run.sh`. |
| `payment-tunnel.yml` — Payment IPN tunnel | Chỉ `workflow_dispatch` trên `main` | Thao tác tay `status`, `install`, `stop` cho tunnel IPN sandbox (cổng loopback mặc định `18081`) qua `scripts/ipn-tunnel/run.sh`. |
| `search-operations.yml` — Search operations | Chỉ `workflow_dispatch` trên `main` | Thao tác tay `status`, `prepare`, `pilot`, `verify-pilot`, `batch`, `enable`, `disable` qua `scripts/search-ops/run.sh`. |
| `search-benchmark.yml` — Search benchmark | Chỉ `workflow_dispatch` trên `main` | Mở SSH loopback tới EmbeddingGemma `127.0.0.1:8100`, chạy `scripts/search/benchmark.php` tuần tự với fixtures tổng hợp, kiểm tra shape/check rồi dọn tunnel. |
| `api-tunnel.yml` — API tunnel | Chỉ `workflow_dispatch` trên `main` | Thao tác tay `status`, `install`, `stop` cho tunnel host API qua `scripts/api-tunnel/run.sh`. |

Các workflow deploy thủ công dùng secrets/variables trên GitHub, không lưu giá trị trong README hay mã nguồn. `deploy.yml` kiểm tra bắt buộc `VPS_HOST`, `VPS_USER` và một trong `VPS_SSH_KEY`/`VPS_PASSWORD`; tùy chọn `VPS_PORT`, `VPS_SSH_PASSPHRASE`, `VPS_HOST_FINGERPRINT`; variables `VPS_DEPLOY_PATH` (mặc định `/var/www/datn/backend`), `VPS_PHP_FPM_SERVICE` (mặc định `php8.3-fpm`), `VPS_HEALTHCHECK_URL`, `VPS_AUTO_DEPLOY`. Hai workflow tunnel dùng thêm secret token riêng (`API_TUNNEL_TOKEN`, `IPN_TUNNEL_TOKEN`).

Hướng dẫn đầy đủ: [docs/deploy-vps.md](docs/deploy-vps.md) (nginx + php-fpm, systemd queue, scheduler, backup, migration/rollback), [docs/payment-sandbox.md](docs/payment-sandbox.md), [docs/search-operations.md](docs/search-operations.md), [docs/search-benchmark.md](docs/search-benchmark.md).

## Cấu trúc thư mục

```text
app/
├── Console/Commands/           # demo:seed, demo-catalog:seed, tenant-pool:replenish,
│                               # site-pages:verify-isolation, search:reindex, ...
├── Http/
│   ├── Controllers/Api/
│   │   ├── SuperAdmin/         # quản trị nền tảng (/api/superadmin)
│   │   ├── Merchant/           # owner/staff admin (/api/admin)
│   │   ├── Storefront/         # khách vãng lai + customer (tenant host)
│   │   ├── Tenant/             # controller dùng chung còn giữ lại
│   │   └── *.php               # Auth, callback IPN/VNPay, webhook, app install...
│   ├── Middleware/             # host scope, tenancy admin, RBAC, idempotency, maintenance
│   ├── Requests/               # Api, SuperAdmin, Merchant, Tenant
│   ├── Resources/              # trường dữ liệu trả về
│   └── Responses/              # ApiResponse
├── Jobs/                       # Seed, webhook, tenant pool, embedding
├── Models/                     # Central + tenant models
├── Providers/                  # App, Tenancy
└── Services/                   # Catalog, Checkout, Customer, Inventory, Invoices,
                                # Orders, Payment, Platform, Returns, Search, SitePage,
                                # Subscription, Tenant

config/
├── tenancy.php                 # Host model + tenancy
├── tenant_permissions.php      # Role permissions
└── tenant_pool.php             # Pool thresholds/window

database/
├── migrations/                 # Central migrations
├── migrations/tenant/          # Tenant schema migrations
└── seeders/                    # Site pages, sample store, demo catalog/platform

docs/
├── READING_FLOWS.md            # 7 luồng + 3 câu hỏi R7
├── GUIDE_DOC_CODE.md           # lộ trình đọc code
├── database_schema.md          # schema thực tế
├── MODEL_SCHEMA_MAP.md         # Model -> bảng -> connection
├── refactor-conventions.md     # response conventions
├── demo-data.md                # demo:seed hai cửa hàng
├── deploy-vps.md               # deploy VPS
├── payment-sandbox.md          # vận hành Bank Hub sandbox/IPN
├── search-operations.md        # rollout/rollback tìm kiếm
├── search-benchmark.md         # benchmark EmbeddingGemma
└── BACKEND_REFACTOR_MAP.md     # đối chiếu lịch sử 42c45cd

routes/
├── api.php                     # Webhook, auth, subscription, admin, superadmin, app install
├── admin.php                   # Merchant admin routes
├── tenant.php                  # Storefront/customer routes
└── console.php                 # Scheduler

tests/
└── Feature/                    # API, tenancy, host separation, Contract/, Payments/, Search/
```
