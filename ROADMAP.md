# Lộ trình và trạng thái backend (đã đối chiếu checkout 2026-11-28)

Tài liệu tự chứa cho repo `backend/`. Thay cho lộ trình "Phase 1–10" cũ vốn mô tả các bước đã xong hoặc đã đổi tên. Nội dung dưới đây chia **đã xác minh** và **hạng mục nghiệm thu còn mở**, đối chiếu route, migration, test và bằng chứng vận hành.

Nguồn đối chiếu: `backend/routes/{tenant,api,admin}.php`, `backend/database/migrations/`, `backend/tests/Feature/`, `backend/docs/test-history.md`, và trạng thái dự án trong vault (`Obsidian/00-Bat-dau/Trang-thai-hien-tai.md`, `Obsidian/30-Ke-hoach/Backlog-va-nhac-viec.md`).

---

## 1. Nền tảng đã xác minh

| Hạng mục | Bằng chứng |
|---|---|
| Laravel 13 / PHP 8.3, PostgreSQL schema-per-tenant qua `stancl/tenancy` | `config/tenancy.php`, `app/Providers/TenancyServiceProvider.php`, migration central `tenants`/`domains` |
| Host model 3 tầng: root (merchant), `platform.*` (superadmin), `<shop>.*` (storefront) | `app/Http/Middleware/EnsureHostScope.php`, `config/tenancy.php` (`root_domain`, `platform_domain`), `HostSeparationTest` |
| Auth Sanctum merchant + customer tách actor | `auth:sanctum`, `token.actor:merchant|customer`, `customer.auth`; `HostSeparationTest`, `CustomerAuthFlowTest` |
| RBAC `owner/admin/staff` + nhóm quyền khi mời nhân viên | `config/tenant_permissions.php` (`staff`, `staff_groups`), `TenantStaffInvitationController`, `StaffInvitationFlowTest` |
| Định tuyến storefront/customer theo domain, hỗ trợ `X-Tenant-Host` | `routes/tenant.php`, `UseRequestedTenantHost` |
| Catalog: danh mục cây, sản phẩm, biến thể SKU, thuộc tính EAV, media, ảnh sản phẩm | migration tenant `2026_01_01_000001`, `CatalogApiTest`, `MediaApiTest` |
| Giỏ guest theo session, checkout COD idempotent, hoàn tồn khi hủy | `TenantCheckoutController`, `IdempotencyMiddleware`, `CheckoutCartFlowTest`, `OrderContractTest` |
| Kho: location, inventory level/reservation/movement, stock transfer, hoàn trả | `LocationController`, `InventoryController`, `ReturnController`, `ReturnInventoryFlowTest` |
| Merchant ops: đơn, review, discount, fulfillment, invoice, customer/CRM | `routes/admin.php`, `Contract/*ContractTest.php` |
| Nền tảng: tenant/domain, plans/subscriptions, superadmin API + Filament, apps | `SuperAdmin*Controller`, `app/Filament/**`, `SuperAdminAccessTest` |
| Tạo cửa hàng: tenant pool, claim transaction, fallback khi pool rỗng | `TenantPoolService`, `StoreCreationPoolTest`, `StoreCreationFallbackTest` |
| Puck: `site_pages` draft/published, autosave `expected_version`, publish, media hydrate, 6 trang mặc định | `SitePageService`, `SitePageApiTest`, `SitePageAccessTest`, `TenantSitePageSeeder` |
| Bank Hub sandbox: kết nối theo shop, checkout QR, IPN đối soát, nút mô phỏng | `BankHubService`, `BankHubConnectionController`, `BankHubCheckoutController`, `BankHubIpnController`, `BankHubCheckoutTest` |
| Envelope `{data, meta}` cho resource API, giữ phẳng payload giao thức | `app/Http/Responses/ApiResponse.php`, `tests/Feature/Contract/ResponsesContractTest.php` |

Bằng chứng test gần nhất (từ vault, không chạy lại trong phiên tài liệu): bản gộp Puck/Bank Hub **282 PHPUnit / 1.666 assertions**; checkout cục bộ **267 test / 1.643 assertions**; frontend **104–124 Vitest** tùy checkout. Số liệu phản ánh working tree lúc chạy, dùng `composer test` để xác nhận hiện tại.

---

## 2. Hạng mục nghiệm thu còn mở

Đây là các mục cần đóng để hoàn tất phạm vi bảo vệ (theo `docs/requirements/{pham-vi,srs,truy-vet}.md` và vault). Mỗi mục ghi tiêu chí quan sát và điểm chặn.

| # | Hạng mục | Tiêu chí quan sát | Trạng thái / nguồn |
|---|---|---|---|
| 1 | Cô lập hai chiều trên PostgreSQL thật | Với hai schema tenant, đọc/ghi chéo bị từ chối; chụp trước/sau; AC-N01 | Test hiện dùng SQLite tách file; chưa có phép kiểm PostgreSQL hai chiều. |
| 2 | Checkout đồng thời | Hai giỏ tranh cùng SKU tồn nhỏ; chỉ kết quả đúng số lượng commit; không oversell, không tạo đơn trùng | Idempotency mới kiểm tuần tự; SQLite không chứng minh `lockForUpdate`. ROADMAP cần PostgreSQL cô lập. |
| 3 | p95 `shop-info` và danh sách `products` ở môi trường đích | p95 < 500 ms khi API và PostgreSQL cùng region; ghi công cụ/region/cache | Số cũ 559 ms và 611 ms vẫn vượt; chưa đo môi trường đích. |
| 4 | SePay Bank Hub sandbox thật | Hosted Link liên kết tài khoản mẫu; QR đúng đơn; IPN do SePay phát chuyển `paid`; sai số/sai tài khoản/gửi lặp giữ đúng trạng thái | Chỉ kiểm bằng IPN mô phỏng; cần bằng chứng sandbox thật. |
| 5 | Upload R2 thật | Ảnh tải dưới prefix tenant, tải được qua URL public; giới hạn loại/dung lượng | Test dùng R2 giả lập; chưa có bucket thật xác nhận. |
| 6 | E2E lõi với backend thật | COD hai tenant, tạo shop, Puck draft/publish trên PostgreSQL thử nghiệm | Playwright hiện chủ yếu mock; `full-workflow` cần cấu hình workflow riêng. |
| 7 | Coverage | Baseline % từ `pcov`/xdebug | `php artisan test --coverage` báo "driver not available". |
| 8 | Pint toàn repo | `composer lint` sạch | Còn lỗi style có sẵn ở `routes/api.php` và vài script rời root. |
| 9 | Bảo mật tra cứu đơn công khai | Giảm dữ liệu trả về hoặc dùng token tra cứu đủ mạnh | `GET /api/orders/{orderNumber}` trả resource đầy đủ (rủi ro D8). |
| 10 | Tồn kho không âm | `adjustInventory` chặn số dư âm; có test | `available` có thể âm nếu `qty` âm (D9). |
| 11 | Customer logout idempotent | `POST /api/customer/logout` trả 200 khi token đã thu hồi | Merchant đã idempotent; customer chưa. |
| 12 | Dọn schema mồ côi | Xác minh rồi drop `tenant_shopao`, `tenant_shopao_e2e` có kiểm soát | Chưa xóa; cần xác nhận phạm vi. |
| 13 | CI deploy backend | Một lần GitHub Actions deploy thật thành công | Workflow đang `disabled_manually`; chưa chạy thật. |
| 14 | Giám sát và khôi phục | Health check đọc DB thật, cảnh báo job lỗi, diễn tập backup/restore | Chỉ có `/up`; chưa diễn tập. |
| 15 | Usability/a11y | Audit axe/Lighthouse các màn chính | Chưa thực hiện. |

---

## 3. Thứ tự ưu tiên đề xuất

1. Cài coverage driver + đo baseline (rẻ, mở khóa đánh giá test).
2. Sửa Pint `routes/api.php` và bật gate Pint trong CI (sau khi phần WIP đã commit).
3. Cô lập PostgreSQL hai chiều + checkout đồng thời trên DB cô lập (đóng AC-N01 và tranh chấp khóa).
4. Chốt và đo p95 ở môi trường đích (AC-N02).
5. Guard tồn kho âm + `meta.locations` + test; giảm dữ liệu tra cứu đơn công khai.
6. Thu bằng chứng SePay sandbox thật và upload R2 thật.
7. Diễn tập backup/restore + health/alert; audit a11y.

---

## 4. Quy ước cập nhật

- Chỉ đánh dấu "đạt" khi có lệnh/số liệu tái lập và ghi rõ môi trường (SQLite/mock/PostgreSQL thật/sandbox).
- Số test phản ánh checkout tại thời điểm chạy; xác nhận lại bằng `composer test` trước khi trích.
- Quyết định kiến trúc và đánh đổi: `docs/requirements/thiet-ke-giai-phap.md` (ADR-01/02/03). Nhật ký kiểm thử: `backend/docs/test-history.md`.
