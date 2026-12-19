# DATN Backend - Nền tảng thương mại điện tử đa tenant

Backend Laravel cung cấp REST API cho nền tảng SaaS thương mại điện tử nhiều tenant. Mỗi cửa hàng có schema PostgreSQL riêng; dữ liệu nền tảng (tenant, domain, user, gói cước, app, webhook) nằm ở schema `public`.

![Kiến trúc MVC](docs/architecture.svg)

## Bắt đầu đọc code

Điểm vào ngắn gọn cho người mới (đường dẫn sau R1–R5):

- [docs/READING_FLOWS.md](docs/READING_FLOWS.md) — sơ đồ kiến trúc, bản đồ 36 controller / 4 request / service và hướng dẫn chi tiết 7 luồng: tạo shop, phân quyền, sản phẩm, checkout, thanh toán, tồn kho, site builder.
- [docs/GUIDE_DOC_CODE.md](docs/GUIDE_DOC_CODE.md) — lộ trình đọc request, tenancy, middleware, phân quyền và câu hỏi phản biện.
- [docs/database_schema.md](docs/database_schema.md) — schema `public` vs `tenant{id}` từ migration; [docs/MODEL_SCHEMA_MAP.md](docs/MODEL_SCHEMA_MAP.md) — bản đồ Model → bảng → connection/ngữ cảnh tenant (bổ sung ở R6).
- [docs/refactor-conventions.md](docs/refactor-conventions.md) — envelope `{data, meta}` và các payload phẳng.
- [docs/BACKEND_REFACTOR_MAP.md](docs/BACKEND_REFACTOR_MAP.md) — bảng đối chiếu **lịch sử** tại `42c45cd`, dùng để tra tên cũ → mới, không dùng làm đường dẫn hiện tại.

Ba câu hỏi R7 và câu trả lời đầy đủ (kèm test) ở [docs/READING_FLOWS.md §4](docs/READING_FLOWS.md):

1. **Hạn mức sản phẩm được kiểm tra ở đâu?** Ở [`QuotaService::enforce`](app/Services/Platform/QuotaService.php), được gọi từ [`ProductService::create`](app/Services/Catalog/ProductService.php) khi `POST /api/admin/products` đi qua [`Merchant/ProductController::store`](app/Http/Controllers/Api/Merchant/ProductController.php); test trong [`SuperAdminDomainsTemplatesResourcesTest`](tests/Feature/SuperAdminDomainsTemplatesResourcesTest.php) và [`ProductAdminContractTest`](tests/Feature/Contract/ProductAdminContractTest.php).
2. **Điều gì ngăn hai lần đặt hàng trừ tồn hai lần?** [`CheckoutSubmissionService`](app/Services/Checkout/CheckoutSubmissionService.php) chặn lặp theo `checkout_submissions.scope_hash`; [`OrderPlacementService::place`](app/Services/Checkout/OrderPlacementService.php) gom đơn + giỏ + submission trong một transaction; [`InventoryService::reserve`](app/Services/Inventory/InventoryService.php) khóa `inventory_levels` bằng `lockForUpdate` trước khi tăng `committed`. Test: [`CheckoutCartFlowTest`](tests/Feature/CheckoutCartFlowTest.php), [`InventoryTruthTest`](tests/Feature/InventoryTruthTest.php), [`CheckoutQuoteStaleTest`](tests/Feature/Contract/CheckoutQuoteStaleTest.php).
3. **Vì sao bản nháp chưa hiển thị trên storefront?** [`SitePageService::saveDraft`](app/Services/SitePage/SitePageService.php) chỉ ghi `draft_data`/`draft_version`; chỉ `publish` mới ghi `published_data`/`published_title`/`published_version`; [`Storefront/SitePageController`](app/Http/Controllers/Api/Storefront/SitePageController.php) đọc qua `publishedPage()` nên trang chưa publish trả `404`. Test: [`SitePageApiTest`](tests/Feature/SitePageApiTest.php), [`PuckProductionValidationTest`](tests/Feature/PuckProductionValidationTest.php).

## Kiến trúc

- **Central database (`public`)**: `Tenant`, `Domain`, `User`, `UserTenant`, `Plan`, `Subscription`, `App`, `AppInstallation`, `PlatformInvoice`, `BankHubConnection`, `PaymentNotification`, `CustomerAccount`.
- **Tenant database (schema `tenant<id>`)**: catalog, media, cart, checkout, order, inventory, customer, review, discount, fulfillment, invoice, return, site pages, webhooks.
- **Tenancy**: `stancl/tenancy`, PostgreSQL schema-per-tenant. Tenant được resolve theo domain; admin API resolve theo membership của user.
- **API**: Laravel Sanctum bearer token, middleware RBAC theo role/permission, idempotency cho checkout, rate limit.

## Mô hình host

| Host | Vai trò |
|---|---|
| `<root-domain>` (`localhost`) | Marketing, auth merchant, tạo cửa hàng, `/api/admin/*` |
| `platform.<root-domain>` (`platform.localhost`) | `/api/superadmin/*` (cổng superadmin Next.js) |
| `<shop>.<root-domain>` (`lshop.localhost`) | Storefront, giỏ hàng, checkout, customer account; không có admin API |

- Admin merchant chỉ chạy trên root host. Tenant được chọn bằng header `X-Tenant-Id` nếu có; nếu không, backend dùng membership đầu tiên của user.
- `GET /api/admin/access-context` trả role, permissions, store hiện tại và danh sách `stores` cho UI chọn cửa hàng.
- Tài khoản cần gói cước còn hiệu lực để tạo cửa hàng: `/api/subscription/*` (dùng thử 7 ngày hoặc 250.000 ₫/tháng); thiếu gói trả `402` kèm `code=subscription_required`.
- Sai host trả `404`; thiếu quyền trả `403`; chưa đăng nhập trả `401`.

## Yêu cầu

- PHP 8.3+
- Composer 2
- PostgreSQL 14+ (dev/production)
- Redis khuyến nghị cho cache/queue ở production; dev có thể dùng file cache/queue

## Cài đặt

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
```

Cấu hình `.env` theo môi trường PostgreSQL:

```dotenv
APP_URL=http://localhost:8000

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=datn
DB_USERNAME=postgres
DB_PASSWORD=

TENANCY_ROOT_DOMAIN=localhost
TENANCY_PLATFORM_DOMAIN=platform.localhost

CACHE_STORE=redis
QUEUE_CONNECTION=redis
```

Chạy migration và server:

```bash
php artisan migrate
php artisan tenants:migrate
composer dev
```

`composer dev` chạy `php artisan serve`, queue worker và scheduler. Có thể chạy riêng từng process:

```bash
php artisan serve --host=127.0.0.1 --port=8000
php artisan queue:work
php artisan schedule:work
```

Trên Windows, `php artisan serve` dùng PHP built-in server chỉ một luồng: khi frontend gọi nhiều API đồng thời, một số request bị reset (`net::ERR_CONNECTION_RESET`, axios báo `Network Error`). Dùng Apache của Laragon (mod_php đa luồng, `DocumentRoot` trỏ `backend/public`, cổng 8000) hoặc web server đa luồng khác cho môi trường dev.

Hiệu năng dev: bật OPcache trong `php.ini` của PHP đang chạy Apache (`zend_extension=opcache`, `opcache.enable=1`, `validate_timestamps=1`) — giảm khoảng 250ms/request do không biên dịch lại toàn bộ framework. Có thể đặt `SANCTUM_LAST_USED_AT=false` để bỏ UPDATE `last_used_at` trên mỗi request có token (đánh đổi: không còn thời điểm dùng token gần nhất); mặc định là bật. Kiểm tra schema tenant tồn tại chỉ chạy ở env `local` theo `TENANCY_SCHEMA_CHECK` (`cached` mặc định — kiểm tra một lần rồi nhớ 30 phút/tenant, `always`, `never`).

Các tenant đã tồn tại có thể seed dữ liệu mẫu:

```bash
php artisan tenants:seed --class=TenantSitePageSeeder --tenants=<tenant-id>
php artisan tenants:seed --class=TenantSampleStoreSeeder --tenants=<tenant-id>
```

### Demo catalog (Bếp Nhà / Góc Số)

Command opt-in, mỗi lần chạy nhận đúng một tenant và một profile:

```bash
php artisan demo-catalog:seed <tenant-id> bep-nha
php artisan demo-catalog:seed <tenant-id> goc-so
```

- Dữ liệu đọc từ `database/seeders/data/demo-catalog.json`: mỗi profile đúng 20 sản phẩm, mỗi sản phẩm 1–2 variant với giá VND, giá so sánh và tồn kho. Chi tiết dữ liệu demo ở [docs/demo-data.md](docs/demo-data.md).
- Biến thể của cùng một sản phẩm dùng chung một chiều hiển thị `Phiên bản` để storefront chọn được mọi lựa chọn thay thế; JSON `key` chỉ dùng cho SKU ổn định.
- Chạy lại an toàn: slug sản phẩm/danh mục có tiền tố `demo-<profile>-`, SKU có tiền tố `DEMO-<PROFILE>-`; dòng đã tồn tại được giữ nguyên nên không ghi đè chỉnh tay, và sản phẩm khác của shop không bị chạm tới.
- Toàn bộ ghi nằm trong một transaction của schema tenant. `base_price` lấy giá thấp nhất của variant; variant tồn kho 0 hiển thị "Hết hàng"/"Tạm hết hàng" theo storefront.
- Ảnh demo: `public/demo-media/<profile>.png` được đăng ký một lần trong thư viện media; chỉ sản phẩm đại diện được gắn thumbnail (`bo-noi-gang-trang-men-3-mon` cho Bếp Nhà, `gia-do-dien-thoai-nhom-de-ban` cho Góc Số). Sản phẩm khác dùng trạng thái trống "Chưa có ảnh" của `ProductCard`.
- Từ chối chạy khi `APP_ENV=production` và yêu cầu tenant đã tồn tại. Seed tự động của tenant pool (`TenantSampleStoreSeeder`) giữ nguyên.
- Nội dung sản phẩm tham khảo từ Our Place, NUDIENT, Mous và Inspire Uplift.

## Cấu hình chính

| Biến | Ý nghĩa | Mặc định |
|---|---|---|
| `TENANCY_ROOT_DOMAIN` | Domain gốc cho merchant admin/auth | `localhost` |
| `TENANCY_PLATFORM_DOMAIN` | Domain superadmin API (platform host) | `platform.localhost` |
| `TENANCY_API_DOMAIN` | Host API riêng (ví dụ `api.example.com`) dùng được cho admin/auth/platform; rỗng thì giữ hành vi cũ | — |
| `TRUSTED_PROXIES` | Danh sách IP/CIDR proxy tin cậy cho `X-Forwarded-*` (ví dụ `127.0.0.1` cho cloudflared) | — |
| `CORS_ALLOWED_ORIGINS` | Danh sách origin trình duyệt được phép gọi API; mặc định `*` cho dev | `*` |
| `TENANT_POOL_MAX` | Số tenant mẫu tối đa | `10` |
| `TENANT_POOL_MIN` | Ngưỡng bù pool giờ cao điểm | `3` |
| `TENANT_POOL_OFFPEAK_START` / `_END` | Khung giờ thấp điểm (giờ Việt Nam) | `1` / `5` |
| `TENANT_POOL_TIMEZONE` | Timezone tính giờ thấp điểm | `Asia/Ho_Chi_Minh` |
| `TENANT_POOL_STALE_MINUTES` | Tuổi tối đa của tenant `provisioning` | `60` |
| `CACHE_STORE` | Cache store; dev có thể dùng `file` | `redis` |
| `QUEUE_CONNECTION` | Queue driver; dev có thể dùng `file` | `database` |
| `R2_ACCESS_KEY_ID` / `R2_SECRET_ACCESS_KEY` | Credentials R2 API token, scope đúng bucket | — |
| `R2_BUCKET` | Bucket chứa media | — |
| `R2_ENDPOINT` | `https://<account_id>.r2.cloudflarestorage.com` | — |
| `R2_PUBLIC_URL` | URL public của bucket (`r2.dev` cho dev, custom domain cho production) | — |

## Tạo cửa hàng và tenant pool

- Pool tenant được tạo trước với trạng thái `provisioning` → `pool`; khi user tạo cửa hàng, backend claim tenant `pool` cũ nhất trong transaction, gán domain + owner.
- Pool tenant được seed sẵn 1 sản phẩm mẫu (kèm 2 variant, media, thumbnail) và 6 trang Puck mặc định.
- `php artisan tenant-pool:replenish` chạy mỗi phút:
  - Giờ cao điểm: bù khi còn dưới `TENANT_POOL_MIN`.
  - 01:00–05:00 `Asia/Ho_Chi_Minh`: bù tới `TENANT_POOL_MAX`.
- `FillTenantPool` là queue job unique, không chạy chồng lấn.
- Pool rỗng: `POST /api/auth/stores` fallback tạo tenant đồng bộ.
- Tenant ID pool giữ nguyên sau khi claim; slug user nhập chỉ dùng làm domain.
- Chi tiết luồng code: [docs/READING_FLOWS.md §3.1](docs/READING_FLOWS.md).

## Xác thực và phân quyền

- Đăng ký/đăng nhập merchant: `POST /api/auth/register`, `POST /api/auth/login` (root host).
- Superadmin đăng nhập tại platform host.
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
| `/api/auth/*` | root (+ platform cho login/me/logout) | Đăng ký, đăng nhập, tạo cửa hàng |
| `/api/auth/password/*` | root (+ platform) | `forgot` / `reset` mật khẩu merchant qua email |
| `/api/admin/*` | root | Merchant admin: dashboard, catalog, order, inventory, customer, review, discount, fulfillment, invoice, return, site pages, staff |
| `/api/superadmin/*` | platform | Tenant, plan, subscription, user, dashboard |
| `/api/tenant-info`, `/api/products`, `/api/categories` | tenant | Storefront public |
| `/api/site-pages/{slug}`, `/api/product-layout/{identifier}`, `/api/storefront-theme` | tenant | Trang/bố cục/giao diện Puck đã publish |
| `/api/cart/*`, `/api/checkout`, `/api/orders/*` | tenant | Giỏ hàng, checkout COD/SePay QR, tra cứu đơn; callback VNPay cho đơn cũ |
| `/api/checkout/sepay-bank-hub`, `/api/checkout/sepay-bank-hub/status` | tenant | Điều kiện hiển thị SePay QR và trạng thái thanh toán theo token của đơn |
| `/api/admin/payments/sepay-bank-hub/*` | root | Chủ shop liên kết tài khoản ngân hàng sandbox |
| `/api/webhooks/sepay-bank-hub` | API công khai | Nhận IPN báo giao dịch từ SePay Bank Hub sandbox |
| `/api/customer/*` | tenant | OTP login không mật khẩu (`otp/request`, `otp/verify`), `me`, logout, logout-all, đơn hàng, địa chỉ mặc định, hồ sơ, gửi review |

Route definitions:

- `routes/api.php`: central auth, admin, superadmin, app install.
- `routes/admin.php`: merchant admin routes (được load từ `routes/api.php`).
- `routes/tenant.php`: storefront và customer routes.

Controller/Request/Service sau R1–R5 được tổ chức theo người gọi (`Merchant`, `Storefront`, `SuperAdmin`, `Tenant`) và nghiệp vụ (`Catalog`, `SitePage`, `Payment`, `Inventory`, `Returns`, ...); xem [docs/READING_FLOWS.md §2](docs/READING_FLOWS.md).

### Định dạng response

Mọi endpoint resource trả envelope `{ data, meta }`: `data` là list hoặc entity,
`meta` chứa phân trang và các thông tin phụ (`tenant`, `status_counts`,
`locations`, `summary`, `payment_url`, `token`, `session_id`, ...).
Một số payload **giao thức** giữ phẳng (webhook, VNPay callback, 409 conflict,
`customer/otp/verify`) — xem chi tiết và luật viết Resource trong
[`docs/refactor-conventions.md`](docs/refactor-conventions.md).

## SePay Bank Hub sandbox

Checkout mới nhận `cod` hoặc `banking` (SePay QR). Callback VNPay vẫn phục vụ đơn cũ; không tạo đơn VNPay mới.

- Cấu hình sandbox: `SEPAY_BANK_HUB_ENABLED`, `SEPAY_CLIENT_ID`, `SEPAY_CLIENT_SECRET`, `SEPAY_BANK_HUB_IPN_KEY`.
- `SEPAY_BANK_HUB_SIMULATION_ENABLED=false` mặc định. Đặt `true` (bất kỳ môi trường, kèm cấu hình Bank Hub sandbox) để bật nút mô phỏng và `POST /api/checkout/sepay-bank-hub/simulate`. Route vẫn chỉ hoạt động với base URL sandbox và Bank Hub đang bật. Route trả `202`; chỉ IPN provider mới đánh dấu đơn `paid`.
- `GET /api/checkout/sepay-bank-hub/status` trả thêm `can_simulate` khi đơn đang `pending`, phương thức `banking` và tài khoản nhận hiện tại còn khớp snapshot của đơn.
- Test Bank Hub dùng `Http::fake`, không gọi provider thật.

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
- Admin API: `GET /api/admin/site-pages`, `GET /api/admin/site-pages/{slug}`, `PUT /api/admin/site-pages/{slug}/draft`, `POST /api/admin/site-pages/{slug}/publish` (quyền `site_pages.manage`).
- Public API chỉ trả bản đã publish; media URL được resolve từ bảng `media` của tenant, không nhận URL tùy ý từ client.
- Autosave dùng `expected_version`; version cũ trả `409` kèm `current_version`.
- Seeder mặc định: home, about, contact, shipping-policy, return-policy, privacy-policy.
- Code sau R2/R5: [Merchant/SitePageAdminController](app/Http/Controllers/Api/Merchant/SitePageAdminController.php), [Storefront/SitePageController](app/Http/Controllers/Api/Storefront/SitePageController.php), [SitePageService](app/Services/SitePage/SitePageService.php), [SitePageValidator](app/Services/SitePage/SitePageValidator.php); chi tiết luồng ở [docs/READING_FLOWS.md §3.7](docs/READING_FLOWS.md).

## Background jobs và scheduler

- `SeedTenantSitePages`: seed 6 trang mặc định sau khi migrate tenant.
- `SeedTenantSampleStore`: seed sản phẩm mẫu.
- `FillTenantPool`: bù pool tenant.
- `DispatchWebhookJob`: gửi webhook tenant.
- `tenant-pool:replenish` được schedule mỗi phút.

Production cần chạy queue worker thường trực và cron:

```cron
* * * * * cd /path/to/backend && php artisan schedule:run >> /dev/null 2>&1
```

## Email (SMTP)

Mail được **queue** (`QUEUE_CONNECTION=database`), nên phải chạy `php artisan queue:work` thì mail mới gửi. Cấu hình `.env`:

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
vendor/bin/pint --test
php artisan test
composer test
```

- Test mặc định dùng SQLite trên máy local; không chứng minh đầy đủ PostgreSQL schema/search_path.
- E2E workflow (frontend `npm run test:e2e:workflow`) đọc OTP từ log: bật `CUSTOMER_OTP_LOG=true` (và nên đặt `MAIL_MAILER=log`), mã ghi vào `storage/logs/laravel.log` theo dòng `CUSTOMER_OTP {"email":...,"code":...}`. Mặc định **tắt**; tuyệt đối không bật ở production vì log chứa mã đăng nhập.
- Chạy full suite trên PostgreSQL bằng **schema riêng** (không dùng bảng thật; `RefreshDatabase` chỉ wipe schema hiện tại):
  ```bash
  DB_CONNECTION=pgsql DB_SCHEMA=<test-schema> TENANCY_TEMPLATE_CONNECTION=pgsql \
  DB_HOST=<db-host> DB_PORT=<db-port> DB_DATABASE=<db-name> \
  DB_USERNAME=<db-user> DB_PASSWORD=<db-password> \
  PGCONNECT_TIMEOUT=5 PGOPTIONS='-c statement_timeout=10000 -c lock_timeout=5000' \
  php artisan test
  ```
  Cần tạo schema trước (`CREATE SCHEMA <test-schema>`); biến shell ghi đè `phpunit.xml` và `.env.testing`. Probe `select current_schema()` đã xác nhận driver `pgsql` + đúng schema, `public` không bị đụng.
- Kiểm tra cách ly `site_pages` trên PostgreSQL thật:
  ```bash
  php artisan site-pages:verify-isolation
  ```
- Không gọi payment gateway thật trong test; checkout test dùng COD.
- Test tạo dữ liệu cô lập, không dùng database thật.
- Chi tiết luồng và test đọc kèm: [docs/READING_FLOWS.md](docs/READING_FLOWS.md), [docs/GUIDE_DOC_CODE.md](docs/GUIDE_DOC_CODE.md).

## Cấu trúc thư mục

```text
app/
├── Console/Commands/           # tenant-pool:replenish, site-pages:verify-isolation
├── Http/
│   ├── Controllers/Api/
│   │   ├── SuperAdmin/         # quản trị nền tảng
│   │   ├── Merchant/           # owner/staff admin (/api/admin)
│   │   ├── Storefront/         # khách vãng lai + customer (tenant host)
│   │   ├── Tenant/             # controller dùng chung còn giữ lại
│   │   └── *.php               # Auth, callback IPN/VNPay, webhook...
│   ├── Middleware/             # host scope, tenancy admin, RBAC, idempotency
│   ├── Requests/               # Api, SuperAdmin, Merchant, Tenant
│   ├── Resources/              # trường dữ liệu trả về
│   └── Responses/              # ApiResponse
├── Jobs/                       # Seed, webhook, tenant pool
├── Models/                     # Central + tenant models
├── Providers/                  # App, Tenancy
└── Services/                   # Catalog, SitePage, Checkout, Payment, Inventory,
                                # Returns, Orders, Invoices, Platform, Search,
                                # Subscription, Tenant, Customer

config/
├── tenancy.php                 # Host model + tenancy
├── tenant_permissions.php      # Role permissions
└── tenant_pool.php             # Pool thresholds/window

database/
├── migrations/                 # Central migrations
├── migrations/tenant/          # Tenant schema migrations
└── seeders/                    # Site pages, sample store

docs/
├── READING_FLOWS.md            # 7 luồng + 3 câu hỏi R7
├── GUIDE_DOC_CODE.md           # lộ trình đọc code
├── database_schema.md          # schema thực tế
├── MODEL_SCHEMA_MAP.md         # Model -> bảng -> connection (R6)
├── refactor-conventions.md     # response conventions
└── BACKEND_REFACTOR_MAP.md     # đối chiếu lịch sử 42c45cd

routes/
├── api.php                     # Central/admin/superadmin API
├── admin.php                   # Merchant admin routes
├── tenant.php                  # Storefront/customer routes
└── console.php                 # Scheduler

tests/
└── Feature/                    # API, tenancy, host separation
```

## Triển khai VPS

- CI/CD: `.github/workflows/deploy.yml` — push `main` → `php artisan test` → SSH deploy (secrets: `VPS_HOST`, `VPS_USER`, `VPS_SSH_KEY`, tùy chọn `VPS_PORT`).
- Hướng dẫn đầy đủ (nginx + php-fpm, TLS wildcard, systemd queue, scheduler, backup, migration/rollback): `docs/deploy-vps.md`.
