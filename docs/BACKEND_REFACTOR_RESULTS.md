# Kết quả refactor backend DATN (R0–R8)

**Cập nhật 20/12/2026 · HEAD `dd5a398` · R0–R8 đã hoàn thành (R8 nghiệm thu ngày 20/12/2026)**

[Kế hoạch R0–R8](BACKEND_REFACTOR_PLAN.md) · [Bảng đối chiếu 364 file](BACKEND_REFACTOR_MAP.md) · [Mốc so sánh R0](BACKEND_REFACTOR_BASELINE.md) · [Bản đồ route/action R5](R5_ROUTES.md) · [Hướng dẫn đọc luồng](READING_FLOWS.md) · [Lộ trình đọc code](GUIDE_DOC_CODE.md) · [Bản đồ Model → bảng → connection](MODEL_SCHEMA_MAP.md) · [Schema dữ liệu](database_schema.md) · [Quy ước response](refactor-conventions.md)

Tài liệu này tổng hợp kết quả R0–R8, cách quay lui từng đợt và bằng chứng nghiệm thu R8 ngày 20/12/2026 tại `dd5a398`. Checkout cô lập khớp 558 file (`app`, `tests`, `config`, `routes`, `database/migrations`): `composer test` đạt 574/584 test, 10 opt-in skipped, 6802 assertion; `composer lint` đạt; `git diff --check` sạch; PostgreSQL tạm + `pgvector` đạt 10/10, 473 assertion và đã xác nhận shutdown sau lỗi tiến trình ban đầu trên Windows. Không ghi Git, không sửa code ứng dụng/test, giữ nguyên WIP `docs/AGENT_CONTEXT.md`.

## 1. Commit theo phase

Lịch sử từ mốc `42c45cd` đến `dd5a398` (trước R8) gồm 8 commit phase R0–R7 và một commit merge `dd5a398` hòa giải README đã publish từ `origin/main` (`be8a56d`). Tại mốc `dd5a398` trước R8, `main` hơn `origin/main` 9 commit; `merge-base` là `be8a56d`.

| Phase | SHA đầy đủ | Commit | Nội dung chính |
|---|---|---|---|
| R0 | `ffa5d00c40dcc99a5b5660c76188bf057c3f8386` | `docs(backend): record refactor plan and baseline` | Thêm kế hoạch, bảng đối chiếu 364 file, mốc R0 |
| R1 | `56a61e979151f20df3ef42e4074a13a64200eb4f` | `refactor(catalog): isolate R1 product writes and variant handling` | Tạo `Catalog/ProductService`, chuyển `ProductVariantService`, thêm 2 test contract |
| R2 | `b0f66767647e25bd684b86f839e0f2f6e5308dbf` | `refactor(site-page): separate R2 validation from publishing` | Tách `SitePageService`/`SitePageValidator`/`SitePageMedia`, gom `SitePage` |
| R3 | `bbfb7a47574ca08a374fea3605352db86c2e4692` | `refactor(checkout): isolate R3 payment callbacks and settlement` | Tách callback VNPay và đối soát Bank Hub/VNPay |
| R4 | `41c0d2011d8bbaf4ba87fbe8971c898d43174182` | `refactor(services): group backend services by business domain` | Chuyển 4 service vào `Payment`, `Inventory`, `Returns`; ghi quyết định 04a–04c |
| R5 | `b3ef2e70305e27bebe891c79bb65d5be0bdef442` | `refactor(http): organize controllers and requests by audience` | Chuyển 36 controller, 4 request theo `Merchant`/`Storefront`; thêm `R5_ROUTES.md` |
| R6 | `b6d1ad875387a797f2295b323b9ab70c04141577` | `test(tenancy): verify sequential cross-tenant jobs and map model schemas` | Thêm `MODEL_SCHEMA_MAP.md`; bổ sung ca hai tenant tuần tự trong `PostgresVectorTest` |
| R7 | `844425bc9163a7ca560441c58af45f7b56b980ea` | `docs(backend): add architecture and workflow reading guides` | Thêm `docs/GUIDE_DOC_CODE.md`, `docs/READING_FLOWS.md`; cập nhật README, schema |
| Hòa giải README | `be8a56d09e997bdf25f447ed16380bd2ee0e8d34` | `docs(backend): update setup, two-store demo, tests and deployment guide` | README đã publish trên `origin/main` (20/12/2026 09:42) |
| Merge README | `dd5a39893cc5eef8c2ff8390e199262d3cb32d19` | `docs(backend): reconcile published README with local refactor paths` | Merge hai cha `844425b` + `be8a56d`; giữ nội dung README đã publish, cập nhật đường dẫn sau refactor |

`dd5a398` không phải phase R0–R7. Commit này chỉ sửa `README.md`, kết hợp phần setup/demo/kiểm thử/triển khai đã publish ở `be8a56d` với các đường dẫn `Merchant`/`Storefront`, `READING_FLOWS`, `GUIDE_DOC_CODE`, `MODEL_SCHEMA_MAP`, `BACKEND_REFACTOR_MAP` của đợt local.

## 2. File đã chuyển, file giữ nguyên và lý do

Bảng đầy đủ 364 đường dẫn tại mốc `42c45cd` nằm ở [BACKEND_REFACTOR_MAP.md](BACKEND_REFACTOR_MAP.md): 48 đường dẫn đổi (36 controller, 4 request, 8 service) và 316 đường dẫn giữ nguyên. Các lớp mới chưa nằm trong con số 364.

### 2.1 Chuyển và tách theo phase

**R1 (`56a61e9`)**

- Chuyển `app/Services/Tenant/ProductVariantService.php` → `app/Services/Catalog/ProductVariantService.php`.
- Thêm `app/Services/Catalog/ProductService.php`; sửa `TenantAdminProductController::store` để gọi `ProductService::create`, giữ controller tên cũ ở đợt này.
- Sửa `tests/Feature/Contract/ProductAdminContractTest.php`: thêm `test_store_suffixes_duplicate_slugs` và `test_store_rolls_back_product_and_keeps_storefront_cache_when_variant_fails`.
- Giữ `ProductVariantService` làm một nơi duy nhất xử lý biến thể; giữ controller cũ đến R5 để diff R1 chỉ thể hiện tách nghiệp vụ.

**R2 (`b0f6676`)**

- Chuyển `Services/Tenant/SitePageDiff.php` → `Services/SitePage/SitePageDiff.php`; `Services/Tenant/SitePageTheme.php` → `Services/SitePage/SitePageTheme.php`.
- Tách `Services/Tenant/SitePageService.php` cũ thành `Services/SitePage/SitePageValidator.php` (git ghi `R061`), thêm `Services/SitePage/SitePageService.php` và `Services/SitePage/SitePageMedia.php`.
- Sửa controller/request/TemplateService và 4 test (`PuckProductionValidationTest`, `SitePageDiffTest`, `SuperAdminDomainsTemplatesResourcesTest`, `TenantDatabaseIsolationTest`).
- Giữ `SitePageDiff` chuyên so sánh phiên bản, giữ `TemplateService` ở `Platform`, giữ chữ ký public và điểm gọi `validatePayload`; không tạo thêm lớp snapshot khi thứ tự publish chưa cần ranh giới mới.

**R3 (`bbfb7a4`)**

- Tách callback VNPay khỏi `TenantCheckoutController` thành `app/Http/Controllers/Api/VNPayCallbackController.php`.
- Tách đối soát thành `app/Services/Payment/BankHubIpnSettlementService.php` và `app/Services/Payment/VNPaySettlementService.php`; `BankHubIpnController` ở lại `Api/` và gọi service đối soát.
- Sửa `routes/tenant.php` (giữ GET/POST callback), thêm 2 assertion vào `tests/Feature/CheckoutCartFlowTest.php`.
- Giữ `QuoteService`, `OrderPlacementService`, `CheckoutSubmissionService`; giữ hai giao thức callback tách biệt; giữ `PaymentNotification::createOrFirst` và các nhánh replay/conflict/stale/dự phòng. `InventoryService`, `ReturnService` còn ở thư mục gốc đến R4.

**R4 (`41c0d20`)**

- Chuyển `Services/BankHubService.php` → `Services/Payment/BankHubService.php`; `Services/VNPayService.php` → `Services/Payment/VNPayService.php`; `Services/InventoryService.php` → `Services/Inventory/InventoryService.php`; `Services/ReturnService.php` → `Services/Returns/ReturnService.php`.
- Cập nhật import ở controller, service, seeder (`FullDemoTenantSeeder`) và test (`FullDemoTenantSeederTest`, `InventoryTruthTest`); cập nhật quyết định 04a–04c trong [BACKEND_REFACTOR_PLAN.md](BACKEND_REFACTOR_PLAN.md).
- Không có binding container, command, scheduler, job đã xếp hàng hay chuỗi FQCN phải đổi; không đổi tên job. Giữ nguyên cả sáu nhóm ở phần 2.3.

**R5 (`b3ef2e7`)** — danh sách đầy đủ và bảng action cũ → mới ở [R5_ROUTES.md](R5_ROUTES.md).

- Chuyển 26 controller sang `Api/Merchant/`: `AdminAccessController`, `BankHubConnectionController`, `CodSettlementController`, `CustomerController`, `DashboardController`, `DiscountController`, `FulfillmentController`, `InventoryController`, `LocationController`, `OrderNotificationController`, `OrderRefundController`, `PaymentReconciliationController`, `PaymentReportController`, `ProductSpecTemplateController`, `ReturnController`, `SitePageAdminController`, `TenantAdminProductController` → `ProductController`, `TenantAdminOrderController` → `OrderController`, `TenantMediaController` → `MediaController`, `TenantAdminReviewController` → `ReviewController`, `TenantAnnouncementController` → `AnnouncementController`, `TenantAttributeController` → `AttributeController`, `TenantStaffController` → `StaffController`, `TenantStaffInvitationController` → `StaffInvitationController`, `TenantSubscriptionController` → `SubscriptionController`, `TenantSupportTicketController` → `SupportTicketController`.
- Chuyển 10 controller sang `Api/Storefront/`: `BankHubCheckoutController`, `CustomerAccountController`, `CustomerAuthController`, `PaymentResumeController`, `SitePageController`, `TenantCartController` → `CartController`, `TenantCheckoutController` → `CheckoutController`, `TenantInfoController` → `InfoController`, `TenantProductController` → `ProductController`, `TenantReviewController` → `ReviewController`.
- Chuyển 4 request sang `Http/Requests/Merchant/`: `StoreProductRequest`, `StoreProductVariantRequest`, `UpdateProductRequest`, `UpdateProductVariantRequest`.
- Sửa `routes/admin.php`, `routes/tenant.php`, import ở `PaymentReconciliationContractTest` và `OrderRefundAndCodSettlementTest`; thêm `docs/R5_ROUTES.md`.

**R6 (`b6d1ad8`)**

- Thêm [MODEL_SCHEMA_MAP.md](MODEL_SCHEMA_MAP.md): 85 class Model trong `app/Models` (không tính trait) và model `Domain` của Stancl; phân loại 44 model tenant, 39 central được pin, 2 phụ thuộc ngữ cảnh (`App`, `AppInstallation`).
- Bổ sung `tests/Feature/Search/PostgresVectorTest.php::test_database_queue_roundtrip_stores_jobs_centrally_and_writes_only_the_tenant_vector` để kiểm hai tenant xử lý tuần tự với cùng product id ở hai schema, job nằm central.
- Không di chuyển Model, không đổi namespace, không thêm migration.

**R7 (`844425b`)** và **hòa giải README (`dd5a398`)**

- Thêm `docs/GUIDE_DOC_CODE.md`, `docs/READING_FLOWS.md`; cập nhật `GUIDE_DOC_CODE.md`, `README.md`, `docs/database_schema.md` (đường dẫn sau R1–R5, 7 luồng, 3 câu hỏi R7).
- `dd5a398` là merge `844425b` + `be8a56d`, chỉ sửa `README.md` để giữ nội dung README đã publish và thay các đường dẫn refactor; không đổi code ứng dụng hay test.

### 2.2 Controller/Request giữ nguyên

- `Api/Tenant/InvoiceController`, `PaymentNoticeController`, `TenantCategoryController` giữ vì cùng được `routes/admin.php` và `routes/tenant.php` tham chiếu; riêng `TenantCategoryController::index` dùng ở cả hai nhóm.
- `Api/Tenant/TenantAdminController` giữ vì không có route trực tiếp; chưa thấy nơi gọi động nhưng giữ đến khi rà xong.
- Controller `Api/SuperAdmin/*`, `Api/*` (Auth, webhook, callback IPN, app install, subscription...) giữ tại chỗ.
- Các request còn lại ở `Http/Requests/Tenant/` giữ đến khi xác định rõ người gọi (theo MAP); không di chuyển request dùng chung theo một phía.

### 2.3 Service/Model giữ nguyên và lý do

- **316 đường dẫn giữ nguyên** theo [BACKEND_REFACTOR_MAP.md](BACKEND_REFACTOR_MAP.md); nhiều dòng chỉ cần sửa import, không đổi vị trí.
- **Sáu nhóm service giữ nguyên** theo quyết định 04b–04c trong [kế hoạch](BACKEND_REFACTOR_PLAN.md) (mục R4):
  - `Platform/BillingService`: giữ ở Platform vì hóa đơn SaaS, xác minh thanh toán, hoàn tiền, đối soát dùng chung `PlatformInvoice`/`SaasTransaction`; tách nhỏ sẽ lẫn tiền gói SaaS với thanh toán đơn shop.
  - `Platform/BackupService`: giữ vì `BackupRun`/manifest và bước dump/verify/restore gắn nhau, không có nơi gọi thứ hai.
  - `Platform/TemplateService`: giữ vì một vòng đời mẫu Puck (soạn, xuất bản, kiểm quyền thành phần, áp dụng cho shop) đã tách khỏi `SitePageService`.
  - `Platform/SupportService`: giữ vì ticket và thông báo cùng cổng hỗ trợ nền tảng, dùng chung audit/kiểm tra tenant.
  - `Search/EmbeddingService`: giữ ở Search vì HTTP/cache/khóa/circuit breaker là một ranh giới embedding; tách lớp con chỉ thêm điểm nối.
  - `Subscription/SubscriptionService`: giữ ở Subscription vì đã cùng nhóm `SubscriptionManager`, điều phối trial/gói và gắn shop, không có phần độc lập cần tách.
- Các nhóm `Checkout`, `Orders`, `Invoices`, `Search`, `Customer`, `Tenant`, `Platform` còn lại giữ nguyên vị trí; không thêm Repository hay lớp chuyển tiếp.
- **Model**: không đổi namespace/class, chỉ lập bản đồ connection và ngữ cảnh ở [MODEL_SCHEMA_MAP.md](MODEL_SCHEMA_MAP.md).
- Thư mục `app/Models`, `app/Http/Resources`, `app/Http/Responses`, middleware, observer, policy, job, mail, support, tenancy giữ nguyên cấu trúc.

## 3. Quay lui theo phase (thứ tự ngược)

Nguyên tắc: thực hiện trên nhánh riêng, dùng `git revert` cho từng commit phase theo thứ tự **R8 → R7 → R6 → R5 → R4 → R3 → R2 → R1 → R0**. Không `reset --hard`, không `checkout --` đè lên cây làm việc; giữ nguyên WIP `docs/AGENT_CONTEXT.md`. Mỗi phase là một đơn vị hoàn tác gồm code, test và tài liệu của phase đó; sau mỗi lần quay lui phải chạy lại kiểm tra của môi trường cô lập (`composer test`, `composer lint`, `git diff --check`). Không dùng dữ liệu thật, tunnel hay dịch vụ ngoài.

### R8 — tài liệu nghiệm thu (chỉ tài liệu)

Quay lui R8 chỉ chạm tài liệu: gỡ/hoàn nguyên `docs/BACKEND_REFACTOR_RESULTS.md` và mục R8 cùng các liên kết kết quả trong `docs/BACKEND_REFACTOR_PLAN.md`; không chạm code ứng dụng, test, route, migration hay frontend. Không cần chạy lại test backend khi chỉ hoàn tác tài liệu R8, nhưng vẫn giữ WIP `docs/AGENT_CONTEXT.md` và kiểm `git diff --check`.

### Lưu ý README đã publish (bắt buộc đọc trước khi quay lui R7 trở xuống)

- `be8a56d` là README đã publish trên `origin/main` (setup, demo hai cửa hàng, kiểm thử, triển khai). `dd5a398` là merge của nhánh local với `be8a56d`, chỉ hòa giải đường dẫn refactor.
- **Không revert `be8a56d` và không dùng `git revert -m 1 dd5a398`**: làm vậy sẽ kéo README về bản R7 cũ và làm mất nội dung README đã publish. Khi quay lui R7 hoặc thấp hơn, giữ nguyên các mục đã publish; chỉ sửa/xóa các dòng liên kết đường dẫn sau refactor trong `README.md`, hoặc merge lại `be8a56d` rồi áp lại phần đường dẫn phù hợp với cây hiện tại.
- Nếu cần bỏ hoàn toàn phần refactor, vẫn giữ `README.md` từ `be8a56d` và cập nhật riêng link tới tài liệu/code còn tồn tại; không đưa README về trạng thái trước khi publish.

### R7 — `844425b` (tài liệu đọc code)

Revert commit này gỡ `docs/READING_FLOWS.md`, `docs/GUIDE_DOC_CODE.md`, khôi phục `GUIDE_DOC_CODE.md` ở thư mục gốc và phần `README.md`/`docs/database_schema.md` của R7. Tài liệu phụ thuộc cần cập nhật cùng lượt: liên kết `READING_FLOWS`/`GUIDE_DOC_CODE` trong `README.md` (chỉ sửa các dòng local, giữ nội dung `be8a56d`), `docs/database_schema.md`; nếu giữ `docs/database_schema.md` làm tài liệu hiện hành thì gỡ liên kết tới các file đã xóa. `docs/refactor-conventions.md` và `docs/BACKEND_REFACTOR_MAP.md` không bị R7 sửa.

### R6 — `b6d1ad8` (bản đồ model và ca tuần tự)

Revert gỡ `docs/MODEL_SCHEMA_MAP.md` và hoàn nguyên các assertion hai tenant tuần tự trong `tests/Feature/Search/PostgresVectorTest.php`. Tài liệu phụ thuộc: liên kết `MODEL_SCHEMA_MAP.md` trong `README.md`, `docs/READING_FLOWS.md`, `docs/database_schema.md` (nếu R7 còn) phải gỡ hoặc thay bằng ghi chú lịch sử; nếu đã revert R7 trước thì chỉ còn liên kết local trong README. Không có Model hay migration nào bị R6 di chuyển nên không cần cập nhật namespace.

### R5 — `b3ef2e7` (controller/request theo người gọi)

Revert đưa 36 controller và 4 request về `Api/Tenant`/`Http/Requests/Tenant`, khôi phục `routes/admin.php`, `routes/tenant.php`, import ở hai test contract và xóa `docs/R5_ROUTES.md`. Tài liệu phụ thuộc phải sửa/gỡ cùng lượt: `docs/READING_FLOWS.md` (§1, §2, các đường dẫn `Merchant`/`Storefront` trong 7 luồng), `docs/GUIDE_DOC_CODE.md`, các đường dẫn controller/service trong `docs/database_schema.md`, bảng cấu trúc thư mục và các câu hỏi R7 trong `README.md` (giữ phần đã publish của `be8a56d`, chỉ chỉnh dòng refactor), ghi chú trạng thái trong tài liệu kết quả nếu muốn giữ lịch sử. Nếu chỉ cần quay lui code R5 mà vẫn giữ tài liệu đọc, phải sửa các link code về đường dẫn cũ và ghi rõ bản đồ R5 là lịch sử.

### R4 — `41c0d20` (gom service theo nghiệp vụ)

Revert đưa `BankHubService`, `VNPayService` về `app/Services/`, `InventoryService` về `app/Services/`, `ReturnService` về `app/Services/`; khôi phục import ở controller, service, seeder và test; cập nhật lại mục quyết định 04a–04c trong kế hoạch (giữ làm lịch sử nếu cần). Tài liệu phụ thuộc: bảng service trong `docs/READING_FLOWS.md`, liên kết `Services/Payment`, `Services/Inventory`, `Services/Returns` trong `docs/database_schema.md`, cây thư mục `README.md` (chỉ sửa dòng đường dẫn local) và các link code trong kết quả R4.

### R3 — `bbfb7a4` (callback và đối soát)

Revert xóa `Api/VNPayCallbackController.php`, `Services/Payment/BankHubIpnSettlementService.php`, `Services/Payment/VNPaySettlementService.php`, đưa xử lý callback VNPay về `Storefront/CheckoutController` (hoặc `Tenant/TenantCheckoutController` nếu R5 đã revert trước — đúng thứ tự ngược), gom đối soát về `BankHubIpnController`, khôi phục `routes/tenant.php` và bỏ 2 assertion thêm ở `CheckoutCartFlowTest`. Tài liệu phụ thuộc: luồng thanh toán/checkout trong `docs/READING_FLOWS.md`, `docs/GUIDE_DOC_CODE.md`, các link callback trong `README.md` và `docs/database_schema.md`, bảng action của `docs/R5_ROUTES.md` (nếu còn), ghi chú R3 trong kế hoạch/kết quả. Giữ nguyên `QuoteService`, `OrderPlacementService`, `CheckoutSubmissionService`.

### R2 — `b0f6676` (SitePage)

Revert khôi phục `Services/Tenant/SitePageService.php` cũ, đưa `SitePageDiff`, `SitePageTheme` về `Services/Tenant/`, xóa `Services/SitePage/{SitePageService,SitePageValidator,SitePageMedia}.php`, khôi phục controller/request/TemplateService và 4 test đã sửa. Tài liệu phụ thuộc: `docs/READING_FLOWS.md` §3.7, `docs/GUIDE_DOC_CODE.md`, link `SitePageService`/`SitePageValidator`/controller trong `README.md` và `docs/database_schema.md`, ghi chú R2 trong kế hoạch/kết quả. Không cần đổi `TemplateService` khỏi Platform.

### R1 — `56a61e9` (mẫu tạo sản phẩm)

Revert xóa `Services/Catalog/ProductService.php`, đưa `ProductVariantService` về `Services/Tenant/`, khôi phục `TenantAdminProductController::store` (hoặc `Merchant/ProductController::store` nếu chưa revert R5 — nhưng đúng thứ tự ngược thì R5 đã về trước), bỏ 2 test mới trong `ProductAdminContractTest`. Tài liệu phụ thuộc: luồng sản phẩm trong `docs/READING_FLOWS.md`, câu hỏi 1 trong `README.md` (link `ProductService` và `Merchant/ProductController`), `docs/GUIDE_DOC_CODE.md`, ghi chú R1. Giữ nguyên `StorefrontCache` và các service khác.

### R0 — `ffa5d00` (tài liệu nền)

Revert xóa `docs/BACKEND_REFACTOR_PLAN.md`, `docs/BACKEND_REFACTOR_MAP.md`, `docs/BACKEND_REFACTOR_BASELINE.md` và `docs/BACKEND_REFACTOR_RESULTS.md`. Tài liệu phụ thuộc phải gỡ liên kết cùng lượt: `README.md` (chỉ dòng `BACKEND_REFACTOR_MAP` local, không đụng nội dung đã publish), `docs/READING_FLOWS.md`, `docs/GUIDE_DOC_CODE.md`, `docs/R5_ROUTES.md`, `docs/MODEL_SCHEMA_MAP.md`, `docs/database_schema.md`. Chỉ thực hiện bước này sau khi R8–R1 đã được quay lui; nếu chỉ muốn bỏ tài liệu refactor, vẫn giữ `README.md` từ `be8a56d` và ghi chú lịch sử trong vault/PR thay vì đưa cả repo về `42c45cd`.

## 4. Bằng chứng nghiệm thu R8 (20/12/2026 · `dd5a398`)

Checkout cô lập khớp 558 file thuộc `app`, `tests`, `config`, `routes`, `database/migrations`; không có khác biệt ngoài dự kiến. Không ghi Git, không sửa code ứng dụng/test/frontend, giữ nguyên WIP `docs/AGENT_CONTEXT.md`.

### Backend

| Kiểm tra | Kết quả |
|---|---|
| `composer test` | 574/584 pass, 10 opt-in skipped, 6802 assertion |
| `composer lint` | pass |
| `git diff --check` | sạch |
| PostgreSQL tạm + `pgvector` | 10/10, 473 assertion; đã xác nhận shutdown sau lỗi tiến trình ban đầu trên Windows |
| Race quota tạo sản phẩm | Bằng chứng trước được giữ lại: 20 assertion, kết quả hai tiến trình `[201, 422]`; không chạy lại trong R8 |

10 test opt-in bị skip trong suite mặc định vẫn là: `PostgresVectorTest` (6, `SEARCH_PG_TEST`), `PaymentPostgresTest` (2, `PAYMENT_PG_TEST`), `SuperAdminPostgresIsolationTest` (1, `TENANTIFY_PG_ISOLATION`), `PostgresBackupRestoreDrillIntegrationTest` (1, `TENANTIFY_PG_RESTORE_DRILL`). PostgreSQL dùng cụm tạm + `pgvector`, không dùng DB dùng chung hay provider thật.

### Route

`route:list` mới so với `worker-route-list` của R0: 292 route mỗi bên; domain, method, URI, name và middleware có thứ tự giống hệt. Có 129 action thay đổi theo kế hoạch = 2 action VNPay GET/POST ở R3 (`bbfb7a4`) + 127 action ở R5 (96 Merchant, 31 Storefront); 163 action giữ nguyên; không có khác biệt ngoài kế hoạch.

## 5. Kiểm chứng frontend (WIP, chưa commit)

- `npm run test:e2e`: 10/10 mock, gồm chọn shop và QR stub.
- `npm run test:e2e:journey`: lần đầu bị công cụ dừng do timeout 10 phút (exit 124) trước verdict; log ghi `ChunkLoadError` nhưng nguyên nhân chưa xác nhận. Chạy lại trên Apache + SQLite cô lập đạt 3/3 trong 3.8 phút (exit 0), gồm hai test regular `datn-journey.real` (Puck publish A/B checkout) và `guest-cod.real`. Ngoài ra có tệp untracked cục bộ bổ sung `r8-check-datn-journey.real.spec.ts` tự tạo `R8 Catalog` và kiểm dòng `r8-catalog`; tệp này trùng tiêu đề với test regular nên phải phân biệt, không tính là test regular.
- Vitest bổ sung trong `tests/pages`: login 6, select-store 5, products-new 7 = 18/18.
- Lỗi logout `ERR_ABORTED` của lần chạy trước vẫn chưa xác nhận nguyên nhân (flake chưa xác nhận); không tái hiện trong lần chạy lại.
- Không dùng nhà cung cấp thật; QR chỉ mock stub; frontend chưa commit.

## 6. Hạn chế

- `composer test` mặc định dùng SQLite `:memory:` nên không chứng minh schema-per-tenant PostgreSQL, `search_path`, khóa đồng thời hay `pgvector`; các ca đó chạy riêng trong suite opt-in PostgreSQL (10/10, 473 assertion) và bằng chứng race cũ (20 assertion, `[201, 422]`, không chạy lại ở R8). 10 ca opt-in bị bỏ qua trong suite mặc định.
- Riêng QR và chuyển shop dùng mock; không dùng SePay/VNPay/IPN/SMTP hay nhà cung cấp thật; journey chạy trên Apache + SQLite tạm cô lập, không phải VPS/production/PostgreSQL; lần chạy journey đầu bị công cụ dừng do timeout 10 phút (exit 124) trước verdict, log ghi `ChunkLoadError` nhưng nguyên nhân chưa xác nhận; lần chạy lại exit 0; flake logout trước chưa xác nhận; tệp supplemental untracked chỉ có cục bộ và frontend chưa commit.
- R8 chỉ hoàn tất tài liệu; quay lui R8 chỉ chạm `BACKEND_REFACTOR_RESULTS.md` và mục R8/liên kết trong `BACKEND_REFACTOR_PLAN.md`, không chạm code, test, route, migration hay frontend.
- Không đổi namespace Model, không thêm package/migration/tầng Repository, không sửa ứng dụng hay test trong đợt tài liệu R8; không push/deploy.
