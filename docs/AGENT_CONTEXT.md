# AGENT_CONTEXT — Backend handoff (2026-11-17)

## 19/12/2026 · Bàn giao refactor backend do hết usage

PO đã duyệt R0–R8, mỗi phase một commit. Lúc 22:30 PO yêu cầu dừng và bàn giao do hết usage. Đã dừng 4 worker CommandCode. Chưa push hay deploy. Deploy backend đang bật khi push main. Không reset hoặc stage toàn bộ. Giữ riêng WIP có sẵn trong backend/docs/AGENT_CONTEXT.md và frontend R12.

- Backend main ahead 4 so với origin/main tại 42c45cd. R0 ffa5d00 kế hoạch và mốc so sánh, R1 56a61e9 sản phẩm, R2 b0f6676 SitePage, R3 bbfb7a4 callback VNPay và Bank Hub. Đọc backend/docs/BACKEND_REFACTOR_PLAN.md, BACKEND_REFACTOR_MAP.md, BACKEND_REFACTOR_BASELINE.md. Bảng 364 file phản ánh mốc cũ.
- **Tiếp tục từ R4 chưa commit.** Đã chuyển BankHubService và VNPayService vào Payment, InventoryService vào Inventory, ReturnService vào Returns và sửa import, kể cả seeder và test. Rà git status cả file untracked, diff, xác nhận quyết định giữ/tách Billing, Backup, Template, Support, Embedding, Subscription trước khi commit. Worker dừng trước khi tự review xong. 74 test liên quan đạt, Codex kiểm lại 30 test đạt. R4-test.log kết thúc sau khi dừng worker, 574 đạt, 10 skip, 6802 assertion, lint đạt. Chưa có thay đổi R5–R7 trong repo lúc bàn giao.
- R5 chuyển 25 controller Merchant, 11 Storefront và 4 request theo MAP. Giữ InvoiceController, PaymentNoticeController, TenantCategoryController dùng chung và TenantAdminController chưa có route. Chưa phát tín hiệu R4-ready.txt. Khi resume thay điều kiện chờ cũ bằng xác nhận R4 hoàn tất. Kiểm 292 route gồm middleware theo thứ tự, action đổi trong danh sách duyệt, route cache trên bản tạm.
- R6 có bản nháp MODEL_SCHEMA_MAP.md trong thư mục tạm, chưa đưa vào repo. Cần nghiệm thu ca queue A rồi B cùng ID qua PostgresVectorTest, giữ namespace Model. R7 cập nhật README, GUIDE_DOC_CODE, database_schema và luồng đọc code. R8 chạy composer test/lint, git diff --check, 10 test PG và frontend npm run test:e2e, npm run test:e2e:journey trên môi trường cô lập. Chưa chạy E2E cho đợt này. Bảo toàn frontend WIP.
- Thư mục tạm Windows %TEMP%\datn-backend-20261219-215329 chứa log, base.json, routes-R3.json, pg\bin (PostgreSQL 18.7 kèm pgvector 0.8.2 đã biên dịch riêng), check và indR2. Không dùng DB chung. Cụm tạm kiểm chứng đã dừng. R0 572 đạt, 10 skip. R1/R2 thêm 2 ca, 574 đạt. R3 574 đạt, chỉ 2 action VNPay đổi. PaymentPostgresTest và SuperAdminPostgresIsolationTest đạt 3/3 trên R0 và R3. PostgresVectorTest và PostgresBackupRestoreDrillIntegrationTest đạt 7/7 trên bản R2. Hai tiến trình tranh suất cuối ở check và indR2 trả 201 và 422, chỉ ghi một sản phẩm và một biến thể. Test tạm ProductQuotaRaceTest.php và ProductQuotaRaceWorker.php ở check/tests/Feature, không commit. SKU đã tồn tại trả 500 từ trước R1, chưa thay hành vi.
- Phiên cmdc tại DATN có thể resume sau khi có usage. R4 41874475-b1a6-42d2-b35f-cc6513608a9e, R5 fd67107b-e6cc-495b-bc3e-3503cad0b3ac, R6 68b15f38-36a1-4cf6-8537-2c7069864ba6, R7 b7041aef-4111-4ec1-a079-bd6234659c05. Kiểm tra lại worktree trước khi giao tiếp.

Tài liệu bàn giao cho phiên làm việc tiếp theo. Tổng quan dự án nằm ở `../context.md`; hướng dẫn vận hành nằm ở `../README.md`.

## 19/12/2026 · Bàn giao sau tối ưu kiểm thử

Backend main `ad9cf15` đã push, chỉ đổi kiểm thử. SQLite local đạt 565 test, 10 bỏ qua, 6.659 assertion và Pint đạt. [CI 50344482886](https://github.com/cocdeptraihaha/datn-backend/actions/runs/50344482886) lỗi tại `SuperAdminAnalyticsHealthBackupTest.php:88` (resolved_in_period nhận 0, mong đợi 1). Deploy bị bỏ qua. Bản deploy thành công gần nhất là `ba22640`, API /up trả 200.

Ưu tiên phiên tới: tái hiện lỗi khi UTC và giờ Việt Nam khác ngày. Test dùng now() theo UTC, AnalyticsService hiểu ngày báo cáo theo Asia/Ho_Chi_Minh. Đây là giả thuyết. Kiểm tra ở hai phía nửa đêm với thời gian cố định, giữ kiểm tra KPI và chạy lại suite trước khi deploy.

## Hybrid Search ngày 2026-12-18

- Kế hoạch đã được Product Owner duyệt ngày 18/12/2026: [PLAN_HYBRID_SEARCH_EMBEDDINGGEMMA.md](../../docs/requirements/PLAN_HYBRID_SEARCH_EMBEDDINGGEMMA.md) (nội dung gốc được giữ nguyên; khi mở trong workspace DATN). Mục này chỉ ghi phạm vi mã/kiểm thử/công cụ, không tuyên bố đã deploy production.
- Backend: cấu hình `config/semantic-search.php` (khóa `enabled`, `url`, `model`, `dimensions`, timeout/cache/candidate/min_length, `indexing_enabled`). `App\Services\Search\EmbeddingService` sở hữu cache truy vấn theo tenant, khóa chống trùng và cầu dao; caller kiểm tra feature flag. Các service `ProductEmbeddingService`, `ProductSearchDocumentBuilder`, `KeywordProductSearch`, `SemanticProductSearch`, `HybridRankingService`, `SearchQueryNormalizer`, `ProductSearchService` giữ tìm kiếm từ khóa khi tắt AI/fallback và không đổi hành vi khi không truyền `search`.
- Lưu trữ tenant: migration `database/migrations/tenant/2026_12_18_000001_create_product_embeddings_table.php`, model `App\Models\ProductEmbedding`, observer `ProductObserver`/`ProductVariantObserver`/`CategoryObserver`, job `App\Jobs\GenerateProductEmbedding` (queue `embeddings`), command `search:reindex --tenant|--all [--force] [--dry-run]`. PostgreSQL lưu `public.vector(768)` và truy vấn bằng `OPERATOR(public.<=>)`; SQLite lưu text. Không tự tạo extension `public.vector` nếu thiếu quyền.
- Flag: `SEMANTIC_SEARCH_ENABLED` mặc định tắt; `SEMANTIC_INDEXING_ENABLED` nếu bỏ trống sẽ kế thừa flag tìm kiếm, cho phép backfill trước khi phục vụ. Rollback nhanh bằng cách tắt flag, không cần xóa bảng/migration.
- API công khai giữ envelope cũ: `GET /api/products` hỗ trợ thêm `search`, `category_id`, `sort=relevance|price_asc|price_desc`, `page`, `per_page`; không truyền `search` giữ nguyên hành vi cũ; không trả vector/similarity nội bộ.
- Kiểm thử scoped trong `tests/Feature/Search/`: `EmbeddingServiceTest.php`, `ProductEmbeddingStorageTest.php`, `ProductEmbeddingSyncTest.php`, `ProductSearchDocumentBuilderTest.php`, `HybridRankingServiceTest.php`, `SemanticProductSearchTest.php`, `SearchTenantIsolationTest.php`, `HybridSearchContractTest.php`, `PostgresVectorTest.php`. `PostgresVectorTest` bỏ qua mặc định; chỉ chạy khi đặt `SEARCH_PG_TEST=1` với database cô lập tiền tố `datn_search_test`, loopback và extension vector đã cài (CI dùng `pgvector/pgvector:pg16`). Frontend liên quan có `frontend/src/components/storefront/HeaderSearch.test.tsx`, `frontend/src/page-builder/components/ProductSearch.test.tsx`.
- Runbook và công cụ vận hành: `docs/search-operations.md` (preflight/read-only, rollout, rollback, worker đơn), `docs/search-benchmark.md` và `scripts/search-ops/README.md`; workflow `search-operations.yml`, `search-postgres.yml`, `search-benchmark.yml` và job `check` trong `deploy.yml`. Không chạy `search:reindex --all --force` hoặc thay đổi production khi chưa được duyệt; worker `datn-queue-embeddings` khuyến nghị một tiến trình và tách khỏi `datn-queue`.

## Frontend chuẩn hóa form ngày 2026-12-04

- Frontend `main` tại `4e4ac53` dùng React Hook Form và Zod. Đợt này giữ nguyên endpoint, quyền và hợp đồng API Laravel. Lỗi `422` từ Laravel được gắn vào các ô và dòng biến thể tương ứng.
- Bản backend làm mốc đối chiếu là `7e3935c`. Kiểm chứng đợt form gồm 320 test frontend, TypeScript và ESLint. Các ca gửi form dùng API giả lập.

## P0–P2 ngày 2026-12-04 — Báo giá, tồn kho và đối soát

- Laravel phát báo giá qua `POST /api/checkout/quote`, ràng buộc theo tenant và phiên giỏ. Checkout lưu giá đã chốt, dùng khóa chống lặp, phát hiện báo giá cũ để khách xác nhận lại. Tiền VND và phân bổ giảm giá lấy kết quả từ backend.
- Tồn khả dụng dùng chung cho checkout và vận hành kho. Giữ, xuất và hoàn tồn theo từng đơn. Quyền chuyển trạng thái kiểm tra theo membership của shop và loại thao tác.
- COD lưu hai sự kiện có chứng từ, khách trả tiền và shop thực nhận. Bank Hub IPN xác minh giao dịch, ghi ngoại lệ để Merchant đối soát. Dashboard dùng mốc bàn giao cho doanh thu tiền hàng, mốc thực nhận cho dòng tiền, tách COD chờ chuyển và sandbox.
- **Kiểm chứng cục bộ.** Pint và **375 test, 2.281 assertion** đạt. PostgreSQL hai schema cô lập đã qua ca tranh SKU cuối, lượt voucher cuối, luồng COD và IPN giả lập. Migration nghiệp vụ mới nằm trong `database/migrations/tenant/`.
- **Bàn giao.** P0–P2 đã được push lên backend `main` tại `7e3935c`. Kết quả migration được nêu ở trên thuộc môi trường kiểm thử cô lập. Hồ sơ thuế chưa cấu hình. Triển khai thật và nghiệp vụ P3–P4 cần phạm vi riêng. Khi mở cùng workspace DATN, xem `DATN/docs/requirements/ke-hoach-nghiep-vu-p0-p2.md` để đối chiếu quy tắc và bằng chứng.

## NHẬT KÝ PHIÊN 2026-11-18

> Mục này lưu bàn giao ngày 18/11/2026. Đọc mục P0–P2 phía trên để biết kết quả nghiệp vụ ngày 04/12/2026.

### Đang ở bước nào

- Nhóm A (bug chặn): **A1, A2, A3 xong**. A4 (queue) mới đổi config, **chưa verify được vì DB remote**.
- Việc tiếp theo ngay khi có DB: verify A4 (`queue:work` + `tenant-pool:replenish`) → B1 (store selector ≥2 store) → B2 (pool đủ 10).
- Sau đó: C1 (dọn `storage/query-probe.php`), C2 (cập nhật handoff), D2 (bỏ hardcode API URL).

### Đã làm trong phiên

1. **A3 — autosave Puck 422: ĐÃ SỬA.**
   - `app/Http/Requests/Tenant/SaveSitePageDraftRequest.php`: allowlist `data` cho `content,root,zones`; block/root chấp nhận `readOnly` (array|boolean); `data.content` và `props` dùng `present` thay `required` (mảng rỗng hợp lệ); thêm rule cho block trong `zones`.
   - `app/Services/Tenant/SitePageService.php`: thêm `assertBlocks()` áp cho `content` và từng zone → allowlist `type` vẫn giữ.
   - Test +3 trong `tests/Feature/SitePageApiTest.php`: payload Puck đầy đủ (`readOnly` + `zones`), trang rỗng, block lạ trong zone.
2. **A2 (hỗ trợ backend)**: `TenantAdminProductController@index` thêm filter `category_slug` (mirror public) + test trong `CatalogApiTest`.
3. **A4 — queue: đã đổi config, chưa verify.**
   - `.env`: `QUEUE_CONNECTION=file` → `database`; `config:clear` xong, `config('queue.default') = database`.
   - **Blocker**: PostgreSQL `<db-host>:5432` từ chối IP hiện tại (`pg_hba.conf` no entry). Local `127.0.0.1:5432` có Postgres nhưng không có user `datn_app`.
4. Ghi chú môi trường: frontend từng thiếu `@puckeditor/core`, đã `npm install` (66 package); `package.json`/lock không đổi.

### Kết quả test phiên này

- Backend: **74 tests / 379 assertions pass**, Pint pass cho các file sửa.
- Frontend: **26 tests pass** (thêm 7 test), `tsc --noEmit` pass, `next build` pass.

### Trạng thái git (chưa commit)

- HEAD `a781d4a` = `origin/main`.
- Modified: `app/Http/Controllers/Api/Tenant/TenantAdminProductController.php`, `app/Http/Requests/Tenant/SaveSitePageDraftRequest.php`, `app/Services/Tenant/SitePageService.php`, `tests/Feature/CatalogApiTest.php`, `tests/Feature/SitePageApiTest.php`.
- Untracked: `storage/query-probe.php` (script debug cũ, nên xóa/ignore).

### Lệnh cần chạy ngay khi DB truy cập lại

```bash
cd backend
php artisan queue:work --stop-when-empty     # phải connect DB được
php artisan tenant-pool:replenish            # ngoài off-peak: target = min 3
```

## 0. Tóm tắt dự án & trạng thái tổng thể

> `../context.md` nằm ở root workspace, **không thuộc Git repo nào** và không được publish. Mục này là bản tóm tắt đầy đủ để agent remote đọc được từ repo.

### Workspace

- `backend/` và `frontend/` là **hai Git repo độc lập**; root `DATN/` không phải repo.
- Backend: Laravel 13, PostgreSQL schema-per-tenant (`stancl/tenancy`), Sanctum, Dompdf (hóa đơn PDF).
- Frontend: Next.js 16 App Router, React 19, TypeScript, Tailwind, Puck 0.24.
- Mô hình: SaaS thương mại điện tử đa tenant; mỗi store một schema PostgreSQL riêng.

### Host model hiện tại

- Root `localhost` / `<root-domain>`: marketing, merchant auth, tạo cửa hàng, `/admin`.
- `platform.localhost` / `platform.<root-domain>`: superadmin auth, `/api/superadmin/*` cho cổng Next.js.
- `<shop>.localhost` / `<shop>.<root-domain>`: storefront và customer only.

### Tính năng đã hoàn thành

- Central auth Sanctum, tenant RBAC (`owner/admin/staff`), permission matrix.
- Catalog: sản phẩm, biến thể SKU, danh mục cây, thuộc tính EAV, media.
- Bán hàng: cart guest, checkout COD/VNPay, order, hủy/hoàn tồn.
- Kho: location, inventory level/reservation/movement, stock transfer; hoàn trả.
- Merchant ops: customer/CRM, review, discount, fulfillment, invoice, notification.
- Platform: tenant/domain, plan/subscription, superadmin API, app/webhook.
- Puck site pages: draft/publish/version/media hydration/6 trang mặc định.
- Tenant pool: pre-provision schema, claim khi tạo cửa hàng, worker bù pool.
- Store selector: `/admin/select-store` card UI, `X-Tenant-Id`, danh sách `stores` trong access-context.
- Public title fix: `published_title` không lộ draft title trước publish.

### Trạng thái kiểm thử gần nhất

- Backend: **74 tests / 379 assertions** pass (`php artisan test`, SQLite) — cập nhật 2026-11-18.
- Frontend: Vitest **19 tests**, `tsc --noEmit` pass, `next build` pass.
- Playwright mock: **5 pass / 2 skip**; real-backend E2E pass.
- PostgreSQL thật: `site-pages:verify-isolation` PASS; tenant `lshop` có 6 site page; pool có **3 tenant available**.
- Admin API root 200; admin API tenant/platform 404; superadmin API platform 200/root 404; public storefront API chỉ tenant host 200.

### Việc còn mở (tóm tắt)

- ~~Autosave Puck draft có lúc 422~~ → **đã sửa 2026-11-18** (xem nhật ký đầu file).
- ~~Frontend ProductGrid/CategoryGrid gọi public API trên root; media picker gọi `/media`~~ → **đã sửa 2026-11-18** phía frontend.
- Chưa có UI đủ để test store selector thật vì `lshop` chỉ có 1 store.
- Off-peak pool đủ 10 chưa chạy thật; mới test unit/threshold.
- Production còn cần DNS/TLS wildcard, cấu hình API URL, Redis/cache dùng chung cho worker.

## 1. Git

- Branch: `main`
- HEAD: `a781d4a chore: update boost agent guidelines` (= `origin/main`)
- Remote: đã push, `origin/main` = HEAD
- Working tree (2026-11-18): sửa A2/A3 (5 file) + untracked `storage/query-probe.php`, chưa commit
- Repo này độc lập với `../frontend` (Git repo riêng)

## 2. Đã hoàn thành gần đây

### Puck site pages

- Tenant migration/model `site_pages`; draft/published JSON, version, `published_title`.
- Admin API: `GET /api/admin/site-pages`, `GET /api/admin/site-pages/{slug}`, `PUT .../draft`, `POST .../publish`.
- Public API: `GET /api/site-pages/{slug}` chỉ trả bản publish; media được resolve từ bảng `media`.
- Autosave `expected_version`; stale trả `409`.
- Toàn bộ schema tenant gộp trong một migration `2026_01_01_000001_create_tenant_schema` (gồm cột `published_title`); đã áp cho cả 5 tenant trên DB VPS, public title không còn đổi trước publish.

### Tenant pool

- `config/tenant_pool.php`: max 10, min 3, off-peak 01:00–05:00 `Asia/Ho_Chi_Minh`, stale 60 phút.
- `TenantPoolService`: `provisioning → pool → active`; claim transaction + `lockForUpdate`; fallback tạo đồng bộ khi pool rỗng.
- `tenant-pool:replenish` scheduled mỗi phút, dispatch `FillTenantPool` unique.
- Seed 1 sản phẩm mẫu + 6 trang Puck cho tenant mới.
- DB thật `lshop`: pool hiện có **3 tenant available**, không có tenant test rác.

### Subscription (gói cước tài khoản)

- `subscriptions` gắn với `user_id`; `tenant_id` nullable và được gắn khi tạo cửa hàng đầu tiên (một bản ghi/tài khoản, tái sử dụng cho dùng thử/đăng ký/gia hạn).
- `SubscriptionService`: dùng thử `config('subscription.trial_days')` (mặc định 7 ngày). Hết dùng thử và đã có cửa hàng thì tự chuyển sang gói trả phí; gói trả phí tự gia hạn theo tháng và sinh `PlatformInvoice` mô phỏng (chưa tích hợp cổng thanh toán thật).
- API (root host, Sanctum): `GET /api/subscription`, `GET /api/subscription/plans`, `POST /api/subscription/trial`, `POST /api/subscription/subscribe`.
- `POST /api/auth/stores` trả `402` với `code=subscription_required` khi tài khoản chưa có gói còn hiệu lực.
- `subscriptions:process` scheduled hằng ngày để chốt dùng thử/gia hạn.
- Gói mặc định: `PlanSeeder` tạo `starter` 250.000 ₫/tháng (VND).

### Tách host

- Root `localhost`: merchant auth + `/api/admin/*` + store creation.
- `platform.localhost`: `/api/superadmin/*` (cổng superadmin ở Next.js).
- `<shop>.localhost`: storefront/customer only; admin API trả 404.
- `EnsureHostScope` (`admin`/`platform`/`auth`) và `InitializeTenancyForAdmin` (resolve bằng `X-Tenant-Id` hoặc membership đầu tiên).
- `routes/admin.php` tách khỏi `routes/tenant.php`, load bởi `routes/api.php`.
- `GET /api/admin/access-context` trả `{ data: { tenant, name, domain, role, permissions, stores } }` (dạng C, `ApiResponse::item`).
- API superadmin chặn theo `host.scope:platform` với `config('tenancy.platform_domain')`.

## 3. Contract cho frontend

- Admin API chỉ gọi trên root host: `http://<root>:8000/api/admin/*`.
- Tenant admin chọn bằng header `X-Tenant-Id`; thiếu header thì backend lấy membership đầu tiên.
- Store list cho selector: `stores: [{id, name, domain, role}]`.
- Admin media endpoint: `GET/POST /api/admin/media` (không phải `/api/media`).
- Admin catalog endpoint: `/api/admin/products`, `/api/admin/categories`.
- Public storefront endpoint chỉ có trên tenant host: `/api/products`, `/api/categories`, `/api/site-pages/{slug}`.

## 4. Môi trường local (không commit)

- `backend/.env`:
  - `QUEUE_CONNECTION=database` (đã sửa từ `file` ngày 2026-11-18; Laravel không có queue driver `file`).
  - `CACHE_STORE=file`.
  - Tenancy host đang dùng default `localhost` / `platform.localhost`.
  - DB remote `<db-host>:5432` đang chặn IP hiện tại (`pg_hba.conf`) → chưa chạy được queue/tenant pool thật.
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
- Pint: dùng `composer lint` (scope `app bootstrap config database routes tests`).
  Còn 1 file chưa sạch: `routes/api.php` (`statement_indentation`) — xem
  `docs/REFACTOR_TODO.md` mục C2.
- PostgreSQL isolation PASS; public/admin API smoke trên `lshop` pass.
- Real API host matrix pass: admin root 200, tenant/platform 404; superadmin platform 200/root 404; tenant-info chỉ tenant host 200; platform register 404; platform superadmin login 200.

## 6. Lỗi còn mở

### 6.1. Autosave draft trả 422 — ✅ ĐÃ SỬA 2026-11-18 (giữ lại để tham khảo)

- Endpoint: `PUT /api/admin/site-pages/{slug}/draft` (thấy trên `home`).
- Nghi vấn: `app/Http/Requests/Tenant/SaveSitePageDraftRequest.php:23` dùng `array:type,props,id`, có thể chặt hơn payload Puck (`readOnly` hoặc key phụ ở block/root).
- Chưa lấy được body thực tế; phiên test dừng trước khi bắt Network.
- Bước làm:
  1. Bắt request/response 422 thật từ editor (Network hoặc intercept).
  2. Nới request rule đúng shape Puck nhưng vẫn allowlist `type` và validate `props` trong `SitePageService`.
  3. Thêm test hồi quy: payload có `readOnly` vẫn lưu; component lạ vẫn 422.
- Lưu ý: `published_title` xử lý riêng, không làm public title đổi trước publish.

### 6.2. Preview catalog/media của Puck admin — ✅ ĐÃ SỬA 2026-11-18 phía frontend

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

## 8. Ưu tiên phiên sau (cập nhật 2026-11-18)

1. Mở lại DB (whitelist IP hoặc SSH tunnel) → verify A4: `queue:work` + `tenant-pool:replenish`.
2. Verify admin editor thật (catalog/media/autosave đã sửa) trên root host.
3. Test store selector thật: cần user có ≥2 store; hiện `lshop` chỉ có 1.
4. Test pool đủ 10 trong off-peak hoặc tạm đổi khung.
5. Dọn `storage/query-probe.php`, cập nhật handoff (C1/C2).
