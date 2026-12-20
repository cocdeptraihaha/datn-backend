# Kế hoạch cải thiện khả năng đọc backend DATN

**Bản 4 ngày 20/12/2026 · PO đã duyệt · R0–R8 đã hoàn thành (R8 nghiệm thu ngày 20/12/2026 tại `dd5a398`)**

[Bảng đối chiếu 364 file](BACKEND_REFACTOR_MAP.md) · [Bằng chứng R0](BACKEND_REFACTOR_BASELINE.md) · [Kết quả R0–R8](BACKEND_REFACTOR_RESULTS.md) · [Thiết kế đích](#thiết-kế-đích) · [Thứ tự commit](#thứ-tự-commit) · [Kiểm thử](#kiểm-thử-theo-hành-vi)

Đề xuất thử trên một luồng tạo sản phẩm trước. Chỉ mở rộng khi người đọc tìm được nơi kiểm tra hạn mức, nơi ghi biến thể và nơi trả HTTP 201 mà không cần đọc callback thanh toán hoặc cấu hình toàn nền tảng. Ưu tiên giảm số nơi cần sửa cùng lúc. Nếu lớp mới chỉ chuyển tiếp tham số, giữ cách cũ.

Mốc khảo sát là `42c45cd` trên main. Đếm được 364 file PHP trong app, gồm 62 file Services và 86 file dưới Models (kể cả Concerns). Controllers/Api/Tenant chứa 40 file, gồm cả quản trị shop và storefront. Kiểm kê lại tại R0 nếu HEAD thay đổi. Giữ nguyên phần đang sửa trong docs/AGENT_CONTEXT.md.

## 1. Kết quả cần đạt

Người mới có thể bắt đầu từ route, xác định ai được gọi, dữ liệu thuộc shop nào, quy tắc nào có thể từ chối yêu cầu và test nào chứng minh hành vi. Khi đọc hàm chính, họ thấy rõ thứ tự xử lý và vị trí transaction. Chi tiết từng quy tắc có tên dễ tìm.

- Giữ Laravel, Eloquent, các route file và cơ chế tenancy hiện tại. Không thêm package, tầng Repository chung, migration hay thay đổi frontend.
- Giữ URL, HTTP method, domain, tên route, middleware và thứ tự, quyền, đầu vào, status, header liên quan, JSON và kiểu dữ liệu. Đối chiếu [quy ước response](refactor-conventions.md) với hành vi thực tế. Giữ body rỗng của 204, response phẳng của giao thức, kể cả callback và lỗi 409 hiện có.
- Giữ kết nối DB, thứ tự khóa, phạm vi transaction, cơ chế chống lặp, thời điểm xóa cache, gửi thông báo và đưa job vào hàng đợi. Ghi riêng lỗi có sẵn để PO quyết định.
- Rà toàn bộ app theo ba nhóm **giữ nguyên / di chuyển / tách trách nhiệm**. Mỗi thay đổi cần nêu được vấn đề người đọc gặp. Số dòng chỉ dùng để chọn nơi khảo sát.

## 2. Quy ước đích

| Thành phần | Quy ước | Ví dụ |
|---|---|---|
| Controllers/Api | Tổ chức theo đối tượng gọi. Giữ tên SuperAdmin đang dùng, tách Merchant và Storefront từ Tenant. Phân loại callback theo route thực tế | Merchant/ProductController và Storefront/ProductController |
| Requests | Theo nhóm controller nếu chỉ dùng ở một nhóm. Giữ request dùng chung ở vị trí chung | StoreProductRequest xử lý đầu vào |
| Services | Nhóm theo nghiệp vụ. Giữ Checkout, Orders, Invoices, Search và các nhóm đã rõ. Platform chỉ chứa logic cấp nền tảng | Catalog/ProductService, SitePage/SitePageValidator, Payment/BankHubService |
| Models | Giữ namespace hiện tại trong đợt mặc định. Lập bảng model, schema, cách chọn connection và nơi khởi tạo tenant | User, Customer, Tenant, Order |
| Tests | Giữ test theo hành vi API hoặc nghiệp vụ. Tái sử dụng fixture hẹp và test contract | ProductAdminContractTest |

Controller nhận request, gọi nghiệp vụ, trả response. Truy vấn đơn giản có thể ở lại controller. Chỉ tách class khi có trách nhiệm độc lập. Tên hàm diễn đạt hành động. Chú thích bằng tiếng Anh cho lý do khóa, ranh giới tenant và các ngoại lệ khó suy ra từ code.

### Thiết kế đích

Cây rút gọn dưới đây thể hiện nơi chịu trách nhiệm. Bảng đối chiếu chứa đủ các đường dẫn hiện có. 48 đường dẫn dự kiến đổi gồm 36 controller, 4 request và 8 service. 316 đường dẫn giữ nguyên. Các lớp mới chưa nằm trong con số 364.

```text
app/
├── Http/
│   ├── Controllers/Api/
│   │   ├── SuperAdmin/     quản trị nền tảng
│   │   ├── Merchant/       owner và staff theo quyền
│   │   ├── Storefront/     khách vãng lai và customer
│   │   └── Tenant/         action dùng chung hoặc cần xác minh
│   ├── Requests/           chỉ di chuyển request có một nhóm người gọi
│   ├── Middleware/         host, tenant, quyền, giới hạn truy cập
│   ├── Resources/          trường dữ liệu trả về
│   └── Responses/          giữ ApiResponse
├── Services/
│   ├── Catalog/            ProductService (mới), ProductVariantService
│   ├── SitePage/           SitePageService, SitePageTheme, SitePageDiff, SitePageValidator (dự kiến)
│   ├── Checkout/           QuoteService, CheckoutSubmissionService, OrderPlacementService
│   ├── Payment/            BankHubService, VNPayService, xử lý callback VNPay
│   ├── Inventory/          InventoryService
│   ├── Returns/            ReturnService
│   ├── Platform/           QuotaService, BillingService và dịch vụ nền tảng
│   └── Tenant/             StorefrontCache, DashboardCache, TenantPoolService
└── Models/                 giữ tên class và namespace
```

**Lý do chọn cách này.** Chỉ đổi tên thư mục sẽ giúp tìm file nhưng chưa giải quyết luồng tạo sản phẩm đang nằm trong controller. Chuyển toàn bộ sang module độc lập sẽ đụng cả route, model, policy và job cùng lúc. Phương án chọn giữ khung Laravel, tách từng nghiệp vụ qua một điểm gọi có thể kiểm tra, sau đó mới đổi đường dẫn.

**Ngoại lệ khi phân nhóm.** Cả admin.php và tenant.php đều tham chiếu InvoiceController, PaymentNoticeController và TenantCategoryController. Riêng index danh mục được dùng ở cả hai. Giữ ba class này đến khi có lý do tách theo quyền hoặc dữ liệu trả về. TenantAdminController chưa thấy tham chiếu trực tiếp trong routes, cần kiểm tra nơi gọi động trước khi kết luận. Không xóa file dựa vào tên hoặc kết quả tìm chuỗi.

### Thứ tự commit

**Mỗi phase một commit, tổng cộng 9 commit cho R0–R8.** Gộp code, test, tài liệu và các sửa đổi sau review thuộc cùng phase vào một commit sau khi nghiệm thu. Không tạo commit trung gian.

| Phase | Bước nội bộ | Commit dự kiến |
|---|---|---|
| R0 | 00a–00b | `docs(backend): record refactor plan and baseline` |
| R1 | 01a–01d | `refactor(catalog): isolate product writes and variant handling` |
| R2 | 02a–02c | `refactor(site-page): separate validation from publishing` |
| R3 | 03a–03c | `refactor(checkout): separate payment callbacks from order placement` |
| R4 | 04a–04c | `refactor(services): group backend services by business domain` |
| R5 | 05a–05b | `refactor(http): organize controllers and requests by audience` |
| R6 | 06a | `docs(tenancy): map models to schemas and connection contexts` |
| R7 | 07a | `docs(backend): add architecture and workflow reading guides` |
| R8 | 08a | `docs(backend): record regression results and rollback steps` |

### Các bước kiểm tra trong từng phase

Các mã 00a–08a dùng để giao việc và theo dõi kết quả. Nếu bỏ qua một thay đổi vì chưa chứng minh được lợi ích, ghi lý do trong phần bàn giao của phase.

| Mã | Thay đổi dự kiến | Điều kiện chuyển bước |
|---|---|---|
| 00a | Chốt bản đồ file, danh sách route và thống kê test chạy thật | Ghi cả test bị skip và môi trường |
| 00b | Rà bảng cũ → mới với toàn bộ nơi gọi và các alias import | Không trùng FQCN, không bỏ middleware |
| 01a | Bổ sung đúng ca thiếu trong ProductAdminContractTest nếu có | Test mô tả đúng hành vi hiện tại trước khi chuyển code |
| 01b | Đưa phần ghi của store vào Catalog/ProductService::create, giữ Resource và ApiResponse ở controller | Tạo thành công, từ chối hạn mức, lỗi ghi giữa chừng đều giống mốc cũ |
| 01c | Chuyển ProductVariantService vào Catalog, sửa import cùng lượt | SKU trùng, giữ SKU khi cập nhật và giá biến thể mặc định vẫn đúng |
| 01d | Rà update và thao tác biến thể từng hàm | Chỉ tách khi có quy tắc ghi chung hoặc transaction cần gom |
| 02a | Gom SitePageService, SitePageTheme và SitePageDiff vào SitePage | Diff thuần đường dẫn và tham chiếu |
| 02b | Tách kiểm tra payload, giữ điểm gọi validatePayload cho nơi dùng cũ | Payload sai trả đúng trường, bản nháp và publish có quy tắc riêng |
| 02c | Rà hydrateMedia và snapshot riêng từng phần | Chỉ tạo lớp khi giảm phụ thuộc, giữ đúng dữ liệu publish |
| 03a | Tách callback sang Api/VNPayCallbackController, giữ GET và POST tại routes/tenant.php | Giữ JSON phẳng, không ghi tiền hai lần khi nhận lại callback |
| 03b | Rà BankHub IPN riêng, giữ logic xác định shop và callback hợp lệ | Không nhận giao dịch khác shop, không thay giao thức phản hồi |
| 03c | Rà nhánh replay, conflict, stale và dự phòng của checkout | Không gửi lại thông báo hoặc trừ tồn lần hai |
| 04a | Di chuyển dịch vụ Payment, Inventory, Returns theo từng nhóm độc lập | Giữ binding, lệnh nền và job đang chờ |
| 04b | Rà BillingService theo createInvoice, refundInvoice, applyGatewayEvent và reconcile | Phân biệt tiền gói SaaS với thanh toán đơn hàng của shop |
| 04c | Ghi quyết định giữ hoặc tách cho từng nhóm còn lại ở R4 | Có ví dụ nơi gọi và test tương ứng trước khi tách |
| 05a | Chuyển cặp controller Product và request riêng theo vai trò | Kiểm tra cả hai tên ProductController trong route cache |
| 05b | Chuyển các nhóm còn lại theo từng luồng admin hoặc storefront | Không mất quyền, không thay tên route, không đổi JSON |
| 06a | Ghi bản đồ model và schema, kiểm tra ngữ cảnh worker khi đổi shop | Chưa di chuyển Model |
| 07a | Cập nhật README, sơ đồ và từng hướng dẫn đọc code | Liên kết đến đường dẫn sau di chuyển, ghi rõ mốc lịch sử của bản đồ |
| 08a | Tổng hợp bằng chứng và các quyết định giữ nguyên | Đạt các kiểm tra R8 trước khi đề nghị nghiệm thu |

### Kiểm thử theo hành vi

| Điểm quan sát | Dữ liệu hoặc thao tác | Kết quả phải đối chiếu | Giới hạn |
|---|---|---|---|
| API tạo sản phẩm | Hai yêu cầu đồng thời khi còn đúng một suất, slug khác nhau | Chỉ một sản phẩm được tạo, lỗi hạn mức đúng hợp đồng | Cần hai connection PostgreSQL độc lập, không dùng SQLite kết luận về khóa |
| API đọc sản phẩm | Biến thể lỗi sau khi bắt đầu ghi, đọc lại catalog | Không có sản phẩm dở dang, không lộ dữ liệu shop khác | Lỗi validation trước transaction không chứng minh rollback |
| API xuất bản | Hai người cùng sửa một phiên bản, tải lại trang công khai | 409 đúng payload, bản đã công bố và media đúng shop | Phải kiểm tra cả trường hợp đã có cache |
| API checkout | Gửi lại cùng key và payload, sau đó đổi payload với cùng key | Replay trả đơn cũ, xung đột theo hợp đồng, tồn kho và thông báo chỉ đổi một lần | Kiểm tra riêng trường hợp đang xử lý và báo giá cũ |
| Callback thanh toán | Đúng tiền, sai tiền, gửi lại, sai shop | Trạng thái đơn, đối soát và phản hồi đúng từng giao thức | Fake không xác nhận nhà cung cấp thật |
| Host và quyền | Hai shop có ID trùng, staff thiếu quyền, sai host | Đúng mã từ chối theo từng route, dữ liệu shop B nguyên vẹn | Test HTTP không thay thế kiểm tra queue chạy nối tiếp |

So sánh route như tập có đếm số lần xuất hiện của từng bộ domain, method, URI, name và middleware có thứ tự. Đối chiếu action riêng theo danh sách cho phép. So sánh response bằng fixture cố định, chỉ bỏ biến động đã ghi lý do như timestamp sinh tự động. Giữ kiểu số, null, mảng rỗng, thông báo và trường lỗi. Không kiểm tra private method hoặc số lần gọi helper nội bộ.

## 3. Trình tự thực hiện

Mỗi phase là một đơn vị nghiệm thu và hoàn tác. Trong phase, rà riêng phần di chuyển file và phần thay đổi logic trước khi gộp vào cùng commit. Trong mỗi lần di chuyển, cập nhật đồng thời namespace, import, route, binding và các tham chiếu liên quan.

### [x] R0 · Chốt mốc so sánh và phạm vi

Kết quả 00a–00b: xem [BACKEND_REFACTOR_BASELINE.md](BACKEND_REFACTOR_BASELINE.md). Đã chốt HEAD `42c45cd`, 292 route, 582 test (572 pass, 10 skip PostgreSQL opt-in, 6793 assertion), Pint pass, `git diff --check` sạch, bảng đổi tên không trùng FQCN và không đổi middleware. Không sửa code ứng dụng hay test trong R0; khoảng trống test hạn mức sản phẩm và các ca PostgreSQL ghi cho R1/Codex kiểm.

- Ghi HEAD, trạng thái Git, phiên bản PHP, Composer, hướng dẫn repo và tình trạng Boost. Kiểm tra môi trường test cô lập trước khi chạy Artisan. Nếu cần cài công cụ theo AGENTS.md, xử lý ở môi trường kiểm thử riêng và kiểm tra diff.
- Lập danh sách từng nhóm file, nơi gọi, mức rủi ro, quyết định và test bảo vệ. Dùng `php artisan route:list --json` lưu bản trước sửa trong thư mục tạm. Ghi cả action để đối chiếu với bảng đổi tên.
- Chạy `composer test`, `composer lint`, ghi số pass, fail, skip và lý do. Kiểm tra PostgreSQL tạm có chạy thật các test cô lập schema. Không lấy số liệu cũ từ REFACTOR_TODO.md làm mốc.
- Nếu test hiện tại thiếu bảo vệ cho thay đổi sắp làm, thêm ca tái hiện rủi ro trước khi tách code. Chặn phần phụ thuộc khi chưa có cách kiểm chứng.

### [x] R1 · Làm mẫu bằng chức năng tạo sản phẩm · [Kết quả](BACKEND_REFACTOR_RESULTS.md)

Đọc [store()](../app/Http/Controllers/Api/Merchant/ProductController.php) và [ProductAdminContractTest](../tests/Feature/Contract/ProductAdminContractTest.php). Giữ tên controller ở đợt này để diff chỉ thể hiện việc tách nghiệp vụ (sau R5 controller ở `Merchant/ProductController`).

| Vị trí | Sau khi tách |
|---|---|
| TenantAdminProductController::store | Nhận StoreProductRequest, gọi ProductService::create, trả đúng response cũ |
| Services/Catalog/ProductService::create | Điều phối tạo slug, hạn mức gói, transaction, tạo sản phẩm và biến thể, xóa cache theo đúng trình tự cũ |
| ProductVariantService | Tiếp tục xử lý biến thể, tránh tạo thêm cách xử lý thứ hai |

Ràng buộc quan trọng trong [QuotaService::enforce](../app/Services/Platform/QuotaService.php#L215). Tạo slug trước. Khi tìm thấy tenant, giữ callback ghi sản phẩm và biến thể bên trong transaction central đang khóa tenant. Nhánh không tìm thấy tenant hiện gọi trực tiếp callback, ghi nhận để rà riêng. Không đổi thành kiểm tra hạn mức rồi thả khóa trước khi ghi. Giữ invalidate cache sau khi callback thành công, sau đó load quan hệ và trả 201. Không giả định hai connection tự rollback cùng nhau.

Nghiệm thu bằng ca tạo thành công, chạm hạn mức, lỗi biến thể giữa transaction và truy cập sai shop. So sánh response, bản ghi còn lại sau lỗi và cache. Giữ khác biệt về job tìm kiếm. Hiện update gọi GenerateProductEmbedding::dispatchForTenant có điều kiện, store không gọi trực tiếp. Đọc lại diff để kiểm tra người mới có thể tìm một nơi duy nhất điều phối thao tác tạo. Nếu đạt, áp dụng cho update và thao tác biến thể có cùng vấn đề.

### [x] R2 · Tách SitePage theo trách nhiệm · [Kết quả](BACKEND_REFACTOR_RESULTS.md)

1. Từ SitePageService (nay tách thành [SitePageService](../app/Services/SitePage/SitePageService.php) và [SitePageValidator](../app/Services/SitePage/SitePageValidator.php)), tách kiểm tra theme, độ tương phản, liên kết và loại media. Giữ nguyên đường dẫn trường lỗi và thứ tự kiểm tra.
2. Tách xử lý media và làm sạch payload khi có ranh giới rõ. Giữ SitePageDiff chuyên so sánh phiên bản.
3. Chỉ tách snapshot khi có thể giữ rõ thứ tự trong publish. Khóa trang → so phiên bản nếu có → làm sạch → kiểm tra payload và tương phản → lưu trang → ghi snapshot → xóa cache phiên bản trước nếu có. Giữ chữ ký public hiện tại. Không bắt buộc tạo lớp riêng cho mỗi bước.

Kiểm tra SitePageApiTest, SitePageAccessTest, SitePageDiffTest, PuckProductionValidationTest. Xác minh bản nháp không lộ ra trang công khai, phiên bản cũ bị từ chối với 409, khôi phục đúng dữ liệu, media khác shop bị chặn và cache sau publish đúng.

### [x] R3 · Làm rõ checkout, thanh toán và tồn kho · [Kết quả](BACKEND_REFACTOR_RESULTS.md)

- Giữ QuoteService, OrderPlacementService và CheckoutSubmissionService nếu đã phân nhiệm rõ. Vẽ lại các nhánh đặt hàng hiện có, gồm cả nhánh không có submission, trước khi sửa.
- Tách xử lý VNPay khỏi TenantCheckoutController (nay là [CheckoutController](../app/Http/Controllers/Api/Storefront/CheckoutController.php); callback ở [VNPayCallbackController](../app/Http/Controllers/Api/VNPayCallbackController.php)). Giữ cả GET và POST. Tách riêng phần đối soát trong BankHubIpnController, giữ nhận diện shop và hành vi PaymentNotification::createOrFirst khi nhận lại IPN. Không hợp nhất hai giao thức.
- Giữ nhánh dự phòng khi tính hash ném CheckoutException. Không đồng nhất nhánh này với việc thiếu Idempotency-Key. Replay thành công hiện trả 201 với notify=false. Dùng LegacyVnpayCallbackTest, PaymentPostgresTest và PaymentReconciliationContractTest làm điểm bắt đầu.
- Rà InventoryService và ReturnService theo nơi gọi. Không thay đổi phép tính tiền, trạng thái thanh toán hoặc thứ tự ghi tồn kho.

Chạy CheckoutCartFlowTest, CheckoutQuoteContractTest, CheckoutQuoteStaleTest, CheckoutDiscountQuoteTest, InventoryTruthTest, BankHubCheckoutTest và test callback tìm ở R0. Kiểm tra đặt lặp, báo giá hết hiệu lực, sai số tiền, callback lặp và rollback. Dùng fake hoặc sandbox cô lập. Dùng PostgreSQL tạm cho ca tranh chấp khóa.

### [x] R4 · Rà các dịch vụ còn lại · [Kết quả](BACKEND_REFACTOR_RESULTS.md)

Ưu tiên BillingService, BackupService, TemplateService, SupportService, EmbeddingService và SubscriptionService. Mỗi nhóm ghi rõ hàm điều phối, phần nên tách và lý do giữ phần còn lại. Với billing, kiểm tra tính tiền và trạng thái gói bằng SuperAdminBillingTest. Với backup, dùng storage giả và dữ liệu tạm. Với search, kiểm tra SearchTenantIsolationTest và không gọi dịch vụ embedding thật.

Di chuyển các service còn ở thư mục gốc vào Payment, Inventory hoặc Returns khi giúp định vị rõ hơn. Kiểm tra binding, command, scheduler, job và các tham chiếu dạng chuỗi. Không đổi tên job đã xếp hàng.

**Quyết định 04a–04c**

- **04a · Đã di chuyển**: `BankHubService`, `VNPayService` sang `Services/Payment`; `InventoryService` sang `Services/Inventory`; `ReturnService` sang `Services/Returns`. Sửa namespace và toàn bộ import ở controller, service, seeder, test, gồm `InventoryService` → `Inventory\InventoryService` và `ReturnService` → `Returns\ReturnService`. Không có binding container, command, scheduler, job đã xếp hàng hay tham chiếu FQCN dạng chuỗi trong app/tests/scripts phải đổi; không đổi tên job. Đã làm mới autoload trong môi trường kiểm thử.
- **04b–04c · Giữ nguyên cả sáu nhóm**: không tách lớp chỉ vì số dòng; mỗi nhóm giữ một ranh giới nghiệp vụ và test hiện có.

| Nhóm | Hàm điều phối | Quyết định | Nơi gọi | Test bảo vệ |
|---|---|---|---|---|
| `Platform/BillingService` | `createInvoice`, `payInvoiceSandbox`, `refundInvoice`, `applyGatewayEvent`, `reconcile`, `renewSubscription` | Giữ ở Platform. Hóa đơn SaaS, xác minh thanh toán, hoàn tiền và đối soát dùng chung `PlatformInvoice`/`SaasTransaction`; tách nhỏ sẽ tạo lớp chuyển tiếp và lẫn tiền gói SaaS với thanh toán đơn shop. | `MerchantSubscriptionInvoiceController`, `SaasWebhookController`, `SandboxBillingController`, `SuperAdminPlatformInvoiceController`, `SuperAdminSubscriptionController`, `TransactionController` | `SuperAdminBillingTest`, `MerchantInvoicePlanFlowTest` |
| `Platform/BackupService` | `create`, `restoreDrill`, `restorePostgresDrill` | Giữ ở Platform. `BackupRun`, manifest và bước dump/verify/restore gắn với nhau; không có nơi gọi thứ hai. Test dùng storage/file tạm. | `SuperAdmin/BackupController` | `SuperAdminAnalyticsHealthBackupTest`, `PostgresBackupRestoreDrillIntegrationTest` |
| `Platform/TemplateService` | `createTemplate`, `updateTemplate`, `publish`, `applyTemplateToTenant`, `seedDefaultForTenant`, `assertPageComponentsAllowed` | Giữ ở Platform. Một vòng đời mẫu Puck gồm soạn, xuất bản, kiểm quyền thành phần theo gói và áp dụng cho shop; đã tách khỏi `SitePage/SitePageService`. | `ComponentController`, `TemplateController`, `SeedTenantSitePages` job, `TenantLifecycleService`, `SitePageValidator` | `SuperAdminDomainsTemplatesResourcesTest` |
| `Platform/SupportService` | `createTicketByTenant`, `assign`, `replyByPlatform`, `close`, `publishAnnouncement`, `publishDueAnnouncements` | Giữ ở Platform. Ticket và thông báo cùng thuộc cổng hỗ trợ nền tảng, dùng chung audit và kiểm tra tenant; nơi gọi và test đi qua một service. | `SupportTicketController`, `AnnouncementController`, `TenantSupportTicketController`, `TenantAnnouncementController`, `PublishDueAnnouncements` command | `SuperAdminSupportOwnershipTest` |
| `Search/EmbeddingService` | `health`, `embedQuery`, `embedProduct` | Giữ ở Search. Gói HTTP, cache, khóa và circuit breaker cho một ranh giới embedding; test mock/fake cả service nên tách lớp con chỉ thêm điểm nối. | `ProductEmbeddingService`, `ProductSearchService` | `EmbeddingServiceTest`, `HybridSearchContractTest`, `ProductEmbeddingSyncTest`, `SearchTenantIsolationTest` |
| `Subscription/SubscriptionService` | `current`, `hasAccess`, `startTrial`, `subscribe`, `attachTenant`, `advance` | Giữ ở Subscription. Đã cùng nhóm với `SubscriptionManager`; điều phối trial/gói người dùng và gắn shop, không có phần độc lập cần tách. | `AuthController`, `SubscriptionController`, `TenantLifecycleService`, `ProcessSubscriptions` command | `SubscriptionFlowTest`, `MultiShopSubscriptionFlowTest`, `AuthSubscriptionContractTest`, `SuperAdminSubscriptionContractTest` |

### [x] R5 · Phân nhóm Controller và Request · [Kết quả](BACKEND_REFACTOR_RESULTS.md)

- Lập bảng route → action cũ → action mới dựa trên middleware và người gọi. Ví dụ TenantAdminProductController → Merchant/ProductController, TenantProductController → Storefront/ProductController. Xử lý từng nhóm Catalog, Orders, Checkout rồi các nhóm còn lại.
- Giữ SuperAdmin, Auth và đường dẫn ngoài API đã rõ. Dùng alias import khi hai controller trùng tên trong cùng file. Không di chuyển Request dùng chung theo một phía.
- So sánh route trước và sau, chỉ chấp nhận action đổi theo bảng. Kiểm tra route cache trong môi trường tạm, quyền owner/staff/customer/guest, host sai và truy cập chéo tenant bằng TenantAccessFlowTest và các test contract tương ứng.

### [x] R6 · Làm rõ ranh giới dữ liệu · [Kết quả](BACKEND_REFACTOR_RESULTS.md)

Lập bảng phân loại Models dựa trên migration, connection, cấu hình auth/tenancy và middleware. Đánh dấu trường hợp phụ thuộc ngữ cảnh. Kiểm tra hai shop có ID trùng nhau và worker lần lượt xử lý shop A rồi shop B. Tách bằng chứng theo môi trường.

| Bộ test | Điều kiện chạy | Phạm vi chứng minh |
|---|---|---|
| [TenantDatabaseIsolationTest](../tests/Feature/TenantDatabaseIsolationTest.php) | SQLite tạm do test cấu hình | Ranh giới truy cập giữa shop, chưa xác nhận search_path PostgreSQL |
| [SuperAdminPostgresIsolationTest](../tests/Feature/SuperAdminPostgresIsolationTest.php) | APP_ENV=testing, TENANTIFY_PG_ISOLATION=1, cụm PostgreSQL 16+ dùng một lần | Kiểm tra cô lập PostgreSQL theo các ca hiện có |
| [PaymentPostgresTest](../tests/Feature/Payments/PaymentPostgresTest.php) | APP_ENV=testing, PAYMENT_PG_TEST=1, pdo_pgsql, PAYMENT_PG_DATABASE riêng có tiền tố datn_payment_test | Giao dịch thanh toán trên PostgreSQL, không thay thế kiểm tra hạn mức sản phẩm |

Không dùng tunnel hoặc DB dùng chung. Xác nhận host, cổng và tên DB test trước khi bật các cờ. Nếu thiếu môi trường thì ghi rõ ca chưa chạy. R0 đối chiếu từng kịch bản cần bảo vệ với tên phương thức test, không suy diễn độ phủ từ tên file.

**Quyết định riêng nếu muốn đổi namespace Models.** Kiểm tra tên class đã lưu trong token, quan hệ đa hình, queue, cache, policy, observer, factory và cấu hình. Chỉ đề xuất đổi sau khi chứng minh dữ liệu cũ còn đọc được và có cách quay lui. Không tự đổi namespace hay sửa dữ liệu đã lưu trong kế hoạch mặc định.

### [x] R7 · Hướng dẫn đọc code · [Kết quả](BACKEND_REFACTOR_RESULTS.md)

Bổ sung mục bắt đầu trong [README](../README.md), liên kết tới sơ đồ kiến trúc, bảng model và các luồng tạo shop, phân quyền, sản phẩm, checkout, thanh toán, tồn kho, dựng trang. Mỗi luồng ghi route → middleware → request → controller → service → dữ liệu → test, có liên kết đến file và tên hàm sau refactor. Tái sử dụng tài liệu sẵn có. Soát liên kết sau khi di chuyển.

Kiểm tra độc lập bằng ba câu hỏi. Hạn mức sản phẩm được kiểm tra ở đâu? Điều gì ngăn hai lần đặt hàng trừ tồn hai lần? Vì sao bản nháp chưa hiển thị trên storefront? Mỗi câu phải lần được từ README đến code và test cụ thể.

### [x] R8 · Nghiệm thu toàn bộ · [Kết quả](BACKEND_REFACTOR_RESULTS.md)

Kết quả nghiệm thu R8 ngày 20/12/2026 tại `dd5a398` đã ghi trong [BACKEND_REFACTOR_RESULTS.md](BACKEND_REFACTOR_RESULTS.md) (§4–§6). Quay lui R8 chỉ chạm tài liệu (`BACKEND_REFACTOR_RESULTS.md` và mục R8/liên kết kết quả trong kế hoạch này), không chạm code, test, route, migration hay frontend.

- Chạy lại composer test, composer lint, git diff --check và đối chiếu danh sách route với R0. Báo tách biệt test bỏ qua, lỗi cũ và lỗi mới. Chưa nghiệm thu khi test hoặc lint chưa đạt.
- Xác minh trên PostgreSQL tạm các ranh giới tenant và tính đồng thời. Kiểm tra frontend hiện có với backend local cô lập cho đăng nhập, chọn shop, tạo sản phẩm, giỏ hàng, COD, QR và publish. Đọc frontend/AGENTS.md trước khi chạy, bảo toàn E2E đang sửa và ghi rõ luồng nào dùng mock.
- Bàn giao danh sách file đã tách, file giữ nguyên và lý do, bảng đổi tên, kết quả trước/sau, phần chưa kiểm chứng và cách quay lui từng đợt.

## 4. Phối hợp và xử lý sự cố

Trong từng brief ghi mã bước, file được sửa, hành vi phải giữ, test mục tiêu, kết quả cũ và điều kiện dừng. Nếu đổi tên làm mất route, khôi phục cả import và route cùng đợt. Nếu sai tiền, tồn kho hoặc lẫn tenant, dừng ngay nhánh liên quan, lưu ca tái hiện trên dữ liệu giả và quay lại mốc đạt gần nhất trong môi trường cô lập.

| Tài liệu tham chiếu trong DATN/.agents/skills | Bản nguồn | Cách dùng |
|---|---|---|
| laravel-best-practices | laravel/boost b68ee072 | Đọc rules/architecture.md và quy tắc Laravel liên quan trước mỗi thay đổi |
| improve-codebase-architecture | mattpocock/skills 6634aff3 | Thử bỏ lớp đề xuất. Nếu đầu gọi vẫn đơn giản như cũ, cân nhắc giữ nguyên cấu trúc |
| tdd | mattpocock/skills 6634aff3 | Kiểm tra từ giao diện công khai, từng hành vi một. Với refactor thuần túy, test đặc tả phải chạy xanh cả trước và sau |
| request-refactor-plan | mattpocock/skills 383b6a06 | Bản lịch sử dùng để chia bước kiểm tra trong từng phase, ghi quyết định và phần ngoài phạm vi. Giữ kế hoạch nội bộ |

Sau khi duyệt, Codex chốt phạm vi từng đợt và giao CommandCode triển khai, chạy test, tự review và sửa trong cùng phiên. Codex kiểm tra diff, chạy lại kiểm chứng độc lập và cập nhật Obsidian. Nếu worker bị chặn, báo PO trước khi đổi vai trò.

Mỗi đợt chạy test liên quan, composer test, composer lint và git diff --check. Khi sai khác ngoài dự kiến, dừng phần phụ thuộc, tái hiện trên mốc cũ rồi sửa hoặc hoàn tác riêng thay đổi của đợt theo quyền được cấp. Không reset cây làm việc. Nếu cần đổi API, DB, nghiệp vụ hoặc thiếu khả năng kiểm tra tương thích, trình PO quyết định. Duyệt kế hoạch không tự kích hoạt deploy.
