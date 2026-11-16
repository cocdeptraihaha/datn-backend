# AGENT_CONTEXT — Backend handoff (2026-11-17)

Tài liệu bàn giao cho phiên làm việc tiếp theo. Tổng quan dự án nằm ở `../context.md`; hướng dẫn vận hành nằm ở `../README.md`.

## 1. Git

- Branch: `main`
- HEAD: `450fb81 docs: rewrite backend readme without change log`
- Remote: đã push, `origin/main` = HEAD
- Working tree: còn `M CLAUDE.md` (file generated, không commit, không push)
- Repo này độc lập với `../frontend` (Git repo riêng)

## 2. Đã hoàn thành gần đây

### Puck site pages

- Tenant migration/model `site_pages`; draft/published JSON, version, `published_title`.
- Admin API: `GET /api/admin/site-pages`, `GET /api/admin/site-pages/{slug}`, `PUT .../draft`, `POST .../publish`.
- Public API: `GET /api/site-pages/{slug}` chỉ trả bản publish; media được resolve từ bảng `media`.
- Autosave `expected_version`; stale trả `409`.
- `published_title` migration `2026_11_16_000002` đã chạy cho tenant `lshop`; public title không còn đổi trước publish.

### Tenant pool

- `config/tenant_pool.php`: max 10, min 3, off-peak 01:00–05:00 `Asia/Ho_Chi_Minh`, stale 60 phút.
- `TenantPoolService`: `provisioning → pool → active`; claim transaction + `lockForUpdate`; fallback tạo đồng bộ khi pool rỗng.
- `tenant-pool:replenish` scheduled mỗi phút, dispatch `FillTenantPool` unique.
- Seed 1 sản phẩm mẫu + 6 trang Puck cho tenant mới.
- DB thật `lshop`: pool hiện có **3 tenant available**, không có tenant test rác.

### Tách host

- Root `localhost`: merchant auth + `/api/admin/*` + store creation.
- `platform.localhost`: `/api/superadmin/*` + Filament `/superadmin`.
- `<shop>.localhost`: storefront/customer only; admin API trả 404.
- `EnsureHostScope` (`admin`/`platform`/`auth`) và `InitializeTenancyForAdmin` (resolve bằng `X-Tenant-Id` hoặc membership đầu tiên).
- `routes/admin.php` tách khỏi `routes/tenant.php`, load bởi `routes/api.php`.
- `GET /api/admin/access-context` trả `tenant`, `name`, `domain`, `role`, `permissions`, `stores`.
- Filament panel bind `config('tenancy.platform_domain')`.

## 3. Contract cho frontend

- Admin API chỉ gọi trên root host: `http://<root>:8000/api/admin/*`.
- Tenant admin chọn bằng header `X-Tenant-Id`; thiếu header thì backend lấy membership đầu tiên.
- Store list cho selector: `stores: [{id, name, domain, role}]`.
- Admin media endpoint: `GET/POST /api/admin/media` (không phải `/api/media`).
- Admin catalog endpoint: `/api/admin/products`, `/api/admin/categories`.
- Public storefront endpoint chỉ có trên tenant host: `/api/products`, `/api/categories`, `/api/site-pages/{slug}`.

## 4. Môi trường local (không commit)

- `backend/.env`:
  - `QUEUE_CONNECTION=database` (đã sửa từ `file`; Laravel không có queue driver `file`, worker crash).
  - `CACHE_STORE=file`.
  - Tenancy host đang dùng default `localhost` / `platform.localhost`.
- Không còn token debug/test; các token tạm đã xóa.
- Server đã dừng, port 8000 DOWN.

## 5. Kiểm thử

```bash
cd backend
php artisan test
vendor/bin/pint --test
php artisan site-pages:verify-isolation
```

Kết quả gần nhất:

- `php artisan test`: **70 tests / 364 assertions** pass.
- Pint file mới/sửa pass; Pint toàn repo còn lỗi cũ ngoài phạm vi.
- PostgreSQL isolation PASS; public/admin API smoke trên `lshop` pass.
- Real API host matrix pass: admin root 200, tenant/platform 404; superadmin platform 200/root 404; tenant-info chỉ tenant host 200; platform register 404; platform superadmin login 200.

## 6. Lỗi còn mở

### 6.1. Autosave draft trả 422 (ưu tiên)

- Endpoint: `PUT /api/admin/site-pages/{slug}/draft` (thấy trên `home`).
- Nghi vấn: `app/Http/Requests/Tenant/SaveSitePageDraftRequest.php:23` dùng `array:type,props,id`, có thể chặt hơn payload Puck (`readOnly` hoặc key phụ ở block/root).
- Chưa lấy được body thực tế; phiên test dừng trước khi bắt Network.
- Bước làm:
  1. Bắt request/response 422 thật từ editor (Network hoặc intercept).
  2. Nới request rule đúng shape Puck nhưng vẫn allowlist `type` và validate `props` trong `SitePageService`.
  3. Thêm test hồi quy: payload có `readOnly` vẫn lưu; component lạ vẫn 422.
- Lưu ý: `published_title` xử lý riêng, không làm public title đổi trước publish.

### 6.2. Preview catalog/media của Puck admin

- Frontend đang gọi public API trên root (`/api/products`, `/api/categories`) và `/api/media` → 404.
- Backend đã có endpoint admin tương ứng (`/api/admin/products`, `/api/admin/categories`, `/api/admin/media`); phía frontend cần đổi endpoint hoặc thêm prop mode cho editor.
- Không cần đổi API backend trừ khi shape admin khác yêu cầu.

## 7. Cách bật lại môi trường test

```bash
cd backend
php artisan serve --host=127.0.0.1 --port=8000
php artisan queue:work --sleep=3 --tries=3
php artisan schedule:work
```

Kiểm tra nhanh:

```bash
curl http://127.0.0.1:8000/up
curl -H "Host: localhost" http://127.0.0.1:8000/api/tenant-info        # 404
curl -H "Host: lshop.localhost" http://127.0.0.1:8000/api/tenant-info  # 200
```

## 8. Ưu tiên phiên sau

1. Sửa 422 autosave (mục 6.1) + test hồi quy.
2. Kiểm tra lại admin editor sau khi frontend sửa catalog/media endpoint.
3. Nếu cần test store selector thật: user phải có ≥2 store; hiện `lshop` chỉ có 1.
4. Nếu muốn test pool đủ 10: chạy trong 01:00–05:00 `Asia/Ho_Chi_Minh` hoặc tạm đổi khung off-peak.
