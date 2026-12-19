# Mốc so sánh R0 — backend DATN

**Ngày chốt:** 19/12/2026 (22:16, giờ máy) · **HEAD:** `42c45cd5722653bab2a07cc5702d3ac31aab0265` (`main`)

Tài liệu này ghi bằng chứng R0 cho [kế hoạch R0–R8](BACKEND_REFACTOR_PLAN.md) và [bảng đối chiếu](BACKEND_REFACTOR_MAP.md). Các lệnh của worker chạy tại `DATN/backend/`, không ghi Git, không sửa code ứng dụng hay test; nhật ký thô là các tệp `worker-*` trong thư mục tạm của phiên. Worker không đọc `.env` và không chạy PostgreSQL trong R0; Codex kiểm tra độc lập PostgreSQL và Boost ở mục 6.

## 1. Trạng thái Git và môi trường

| Hạng mục | Bằng chứng |
|---|---|
| HEAD | `42c45cd` (`main`), trùng mốc khảo sát trong kế hoạch |
| Trạng thái lúc bắt đầu R0 | Chỉ có thay đổi sẵn có `M docs/AGENT_CONTEXT.md` (+6 dòng, giữ nguyên) và hai tài liệu untracked `docs/BACKEND_REFACTOR_PLAN.md`, `docs/BACKEND_REFACTOR_MAP.md` |
| CodeGraph | `backend/.codegraph` không tồn tại (`Test-Path` trả `False`); không dùng CodeGraph |
| PHP / Composer | PHP 8.3.26 (ZTS, VS16 x64), Composer 2.10.3 |
| Package chính | Laravel 13.33.0, laravel/boost 2.7.0, PHPUnit 12.5.34, stancl/tenancy 3.10.1, laravel/pint 1.30.5 |
| Môi trường test | `phpunit.xml`: `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `TENANCY_TEMPLATE_CONNECTION=sqlite`, cache/mail/session `array`, queue `sync` |
| Ghi chú WIP đồng thời | Từ 22:02–22:11, các phiên worker khác bắt đầu sửa `app/` và `tests/` cho R1/R2 (Catalog, SitePage). Các bằng chứng dưới đây được chụp lúc 21:56–21:59, trước khi WIP xuất hiện; HEAD không đổi. R0 không chạm các thay đổi đó |

## 2. Bằng chứng lệnh (00a)

| Lệnh | Kết quả | Nhật ký |
|---|---|---|
| `php artisan route:list --json` | exit 0; 292 route | `worker-route-list.json` (21:56:59) |
| `composer test` | exit 0; **582 test: 572 pass, 10 skip, 6793 assertion**, 125.213 ms | `worker-test.log` (21:59:17) |
| `composer lint` | exit 0; Pint `passed` | `worker-lint.log` (21:57:01) |
| `git diff --check` | exit 0, không có output | `worker-diff-check.log` |

### Test bị skip (10/10)

Kiểm lại riêng từng file lúc 22:16 cho đúng 10 skip:

| File | Số skip | Điều kiện / lý do |
|---|---:|---|
| `tests/Feature/Search/PostgresVectorTest.php` | 6 | `SEARCH_PG_TEST` khác `1` (cần PostgreSQL + pgvector tạm) |
| `tests/Feature/Payments/PaymentPostgresTest.php` | 2 | `PAYMENT_PG_TEST` khác `1` (cần `datn_payment_test*`) |
| `tests/Feature/SuperAdminPostgresIsolationTest.php` | 1 | `TENANTIFY_PG_ISOLATION` khác `1` (cần PostgreSQL 16+ tạm) |
| `tests/Feature/PostgresBackupRestoreDrillIntegrationTest.php` | 1 | `TENANTIFY_PG_RESTORE_DRILL` khác `1` (cần PostgreSQL 18 tạm) |

`database/seeders/data/demo-catalog.json` có trong HEAD nên `DemoCatalogSeederTest` (3 test) và `DemoCatalogTenantBoundaryTest` (1 test) đều chạy pass, không skip.

### Phân bố route

- 292 route, 4 closure (`GET /`, `storage.local`, `storage.local.upload`, `/up`), 288 route trỏ tới controller.
- 78 class controller xuất hiện trong route (gồm 2 controller vendor: Sanctum `CsrfCookieController`, Stancl `TenantAssetsController`).
- Theo middleware: admin 110, tenant 37, superadmin 118, central 23, closure 4.
- 9 route có tên, 0 tên trùng. Không có route nào thiếu class hoặc thiếu method so với action.
- 39/40 controller dưới `Api/Tenant` có route. `TenantAdminController` không có route và không được tham chiếu ở đâu khác tại HEAD (`git grep HEAD` chỉ thấy khai báo class).

## 3. Xác minh bản đồ và bảng đổi tên (00a–00b)

### Số liệu kế hoạch

| Hạng mục | Kế hoạch | Kiểm thực tế tại HEAD |
|---|---|---|
| Tổng file PHP trong `app/` | 364 | 364; đối chiếu 364 dòng MAP khớp 1-1, không thiếu file |
| Services | 62 | 62 |
| Models (gồm Concerns) | 86 | 86 |
| Controllers/Api/Tenant | 40 | 40 |
| Di chuyển | 48 (36 controller, 4 request, 8 service) | 48 (36/4/8); 316 dòng còn lại giữ nguyên |
| Trùng FQCN đích | Không | Không; cả 48 đường dẫn đích chưa tồn tại tại HEAD |
| Trùng tên route | — | 0 tên trùng |

### Đối chiếu route → action (00b)

- 36 controller dự kiến đổi đều có route và middleware khớp đích:
  - 26 controller đích `Merchant/*` đều nằm trên nhóm có `InitializeTenancyForAdmin` (prefix `api/admin/`).
  - 10 controller đích `Storefront/*` đều nằm trên nhóm `InitializeTenancyByDomain` (storefront/customer).
  - `BankHubCheckoutController` là route tenant; `BankHubIpnController` giữ nguyên ở `Api/` (R3 rà riêng).
- 4 controller giữ nguyên: `InvoiceController` (admin 6 + tenant 1), `PaymentNoticeController` (admin 1 + tenant 1), `TenantCategoryController` (admin 6 + tenant 1; `index` dùng ở cả hai), `TenantAdminController` (0 route).
- Không có middleware nào bị bỏ khi so bảng đổi tên: cần giữ nguyên block middleware khi đổi import ở `routes/admin.php` và `routes/tenant.php`.

### Nơi gọi và alias import cần xử lý khi đổi tên

- Controller chỉ được tham chiếu trong `routes/*.php`, trừ 3 import trong 2 file test (cần sửa cùng lượt ở R5):
  - `tests/Feature/OrderRefundAndCodSettlementTest.php`: `Api\Tenant\CodSettlementController`, `Api\Tenant\OrderRefundController` → `Merchant\*` (2 import).
  - `tests/Feature/Contract/PaymentReconciliationContractTest.php`: `Api\Tenant\PaymentReconciliationController` → `Merchant\PaymentReconciliationController` (1 import).
- 4 request đổi (`StoreProductRequest`, `UpdateProductRequest`, `StoreProductVariantRequest`, `UpdateProductVariantRequest`) chỉ được dùng trong `TenantAdminProductController`; không có nơi gọi nào khác trong `app/`, `routes/`, `tests/`, `database/`.
- Service đổi: không có binding thủ công hay chuỗi FQCN trong `app/Providers`, `config/`, `database/`, `routes/`. Tham chiếu là import/class reference:
  - `BankHubService` (6 file), `InventoryService` (12 file), `ReturnService` (2 file), `ProductVariantService` (2 file tại HEAD: controller + chính nó), `SitePageDiff` (3 file, có `SitePageDiffTest`), `SitePageService` (9 file, kể cả `CreateSitePageRequest`, `SaveSitePageDraftRequest`, `TemplateService`), `SitePageTheme` (3 file), `VNPayService` (2 file).
- `TenantAdminProductController::store` gọi `ProductVariantService` qua import; R1 chuyển sang `Catalog\ProductVariantService` phải cập nhật cả import lẫn controller.

## 4. Đối chiếu test theo bảng hành vi kế hoạch

| Điểm quan sát | Test hiện có tại HEAD | Khoảng trống ghi nhận cho R0 |
|---|---|---|
| Tạo sản phẩm: hạn mức / hai yêu cầu đồng thời | `SuperAdminDomainsTemplatesResourcesTest::test_resource_quotas_overrides_feature_flag_priority_and_downgrade_keeps_data` đã kiểm giới hạn sản phẩm trả HTTP 422 `errors.products`; không cần thêm ca trùng trong `ProductAdminContractTest` | Ca tranh chấp 2 connection PostgreSQL chưa có trong bộ test thường và không chạy được ở SQLite; Codex đã kiểm riêng bằng hai tiến trình (mục 6) |
| Tạo sản phẩm: rollback biến thể lỗi, đọc chéo shop | Tại `42c45cd`, `ProductAdminContractTest` có `test_duplicate_sku_inside_the_payload_is_rejected_on_store` và `test_simple_product_keeps_its_default_variant_price_in_sync`; `TenantDatabaseIsolationTest` (đọc/ghi chéo shop). Ca rollback/cache và suffix slug là bổ sung ở R1 (01a), không có ở mốc `42c45cd` | Không thêm ca vào mốc R0; R1 mang các ca rollback/cache và slug |
| Xuất bản trang: 409, cache, media khác shop | `SitePageApiTest` (409 + `current_version` ở root, draft/published, cache), `SitePageAccessTest`, `PuckProductionValidationTest`, `SitePageDiffTest` | Ca hai người publish đồng thời chưa chạy trên SQLite; cần PG/khóa riêng nếu muốn chứng minh race |
| Checkout: replay cùng key, đổi payload, báo giá cũ | `CheckoutCartFlowTest::test_duplicate_checkout_with_same_idempotency_key_creates_one_order_and_deducts_stock_once`; `CheckoutQuoteStaleTest` (409 `idempotency_key_conflict`, stale token, key mới), `CheckoutQuoteContractTest`, `CheckoutDiscountQuoteTest` | Nhánh đang xử lý (in-flight) chưa có ca cục bộ; cần PG cho tranh chấp |
| Callback thanh toán | `BankHubCheckoutTest` (17 test: replay, sai tiền, khác shop, hết hạn), `LegacyVnpayCallbackTest`, `PaymentReconciliationContractTest`; `PaymentPostgresTest` (2 test) bị skip trong `composer test` cục bộ, Codex đã chạy riêng pass (mục 6) | Không còn ca bị bỏ qua chưa kiểm chứng trong phạm vi PostgreSQL đã chạy của Codex |
| Host, quyền, hai shop trùng ID | `TenantAccessFlowTest`, `TenantDatabaseIsolationTest`, `SitePageAccessTest`, `PaymentReconciliationContractTest`; Codex chạy riêng `SuperAdminPostgresIsolationTest` pass (mục 6) | `TenantDatabaseIsolationTest` dùng ID khác nhau; ca hai shop trùng ID được kiểm ở test PostgreSQL opt-in; không có bằng chứng test worker xử lý tuần tự shop A rồi shop B |

## 5. Kết luận R0

- 00a đạt: đã chốt HEAD, bản đồ 364 file, danh sách route 292 (có action), kết quả `composer test` 582/572/10/6793, `composer lint` pass, `git diff --check` sạch.
- 00b đạt: bảng cũ → mới không trùng FQCN, không đổi middleware, đối chiếu 36 controller theo middleware/route khớp đích; bổ sung 3 import trong 2 file test cần sửa ở R5 vào MAP.
- Điều kiện test cho R1: giới hạn sản phẩm HTTP 422 `errors.products` đã có trong `SuperAdminDomainsTemplatesResourcesTest::test_resource_quotas_overrides_feature_flag_priority_and_downgrade_keeps_data`, không thêm ca trùng; R1 bổ sung các ca rollback/cache và suffix slug (01a). Tranh chấp đồng thời đã được Codex kiểm tra riêng ở mục 6.
- Không có blocker cho R0. Không có thay đổi code ứng dụng, test, Git hay vault từ phiên này.

## 6. Bằng chứng kiểm tra độc lập của Codex (mốc `42c45cd`)

- Boost 2.7 cài trên bản sao tạm cô lập; `route:list` cho cùng 292 route; `composer test` cho 572 test pass, 10 skip, 6793 assertion.
- Chạy riêng `PaymentPostgresTest` (2 test) và `SuperAdminPostgresIsolationTest` (1 test): **3/3 pass, 293 assertion** trên PostgreSQL 18.7 + pgvector 0.8.2 tạm.
- Kiểm tra tranh chấp quota tạo sản phẩm bằng hai tiến trình trên môi trường tạm: kết quả **201 và 422**, còn đúng một sản phẩm và một biến thể, 20 assertion.
