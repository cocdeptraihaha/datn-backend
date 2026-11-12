# Lịch sử kiểm thử và điểm còn tồn đọng

Cập nhật lần cuối: **12/11/2026**

Tài liệu này ghi lại các kiểm thử đã chạy và kết quả có thể xác nhận từ lịch sử Git, đầu ra lệnh trong phiên làm việc, cùng các phần chưa được kiểm chứng. Các giai đoạn 1–3 được mô tả theo nhóm test/commit vì không còn số liệu chạy test đáng tin cậy cho từng giai đoạn riêng.

## Môi trường và lệnh kiểm thử

| Phần | Lệnh | Bộ công cụ |
|---|---|---|
| Backend | `composer test` | Laravel PHPUnit |
| Frontend unit/component | `npm run test` | Vitest |
| Frontend E2E | `npm run test:e2e` | Playwright, Chromium |
| Kiểm tra kiểu frontend | `npx tsc --noEmit` | TypeScript |

## Lịch sử

### Giai đoạn 1–3: kiểm thử API và nghiệp vụ backend

Các commit trước giai đoạn 4 bổ sung kiểm thử cho catalog, tồn kho/đơn hàng, khách hàng, review, fulfillment, thao tác vận hành, discount, invoice, notification và return. Những commit tiêu biểu:

- `a3f8249` — inventory và order API
- `06d06ad` — customer, review và fulfillment API
- `7bc233d` — discount, invoice, notification và return
- `5b68570`, `f8bfb48` — luồng restock hàng trả về

Trong quá trình kiểm thử restock đã phát hiện và sửa lỗi gắn hàng hoàn trả vào biến thể đơn hàng/địa điểm mặc định (`ce26b96`), sau đó bổ sung test hồi quy.

Không ghi số test pass riêng cho từng giai đoạn ở đây vì không có log xác thực cho các mốc đó. Trước khi bắt đầu giai đoạn 5, backend có **28 test, 104 assertions** theo lần chạy ghi nhận trong phiên.

### Giai đoạn 4: giao diện theo role và luồng liên trang

- `93d34b0` — test menu Merchant Admin theo role.
- `ed928b4` — E2E staff, owner quản lý staff và checkout.
- `npm run test`: **3 test đạt**.
- `npm run test:e2e`: **4 test đạt** (3 luồng mới và smoke test form đăng nhập).
- `npx tsc --noEmit`: đạt.

E2E giai đoạn này dùng `page.route` để mock API; các test xác nhận hành vi giao diện, không gọi backend thật.

### Giai đoạn 5: phân quyền và cách ly tenant

- `d173158` — API staff: unauthenticated/sai token, staff bị từ chối tạo/xóa thành viên, admin không xóa admin khác; kiểm tra side effect.
- `90b91f3` — API super admin: unauthenticated/sai token và user thường bị từ chối các thao tác nhạy cảm; kiểm tra dữ liệu không đổi.
- `b2493a6` — integration test dùng Stancl database tenancy bootstrapper với SQLite database riêng cho mỗi tenant.

Kết quả cuối:

| Kiểm thử | Kết quả |
|---|---:|
| `TenantAccessFlowTest.php` | 11 test, 46 assertions đạt |
| `SuperAdminAccessTest.php` | 4 test, 16 assertions đạt |
| `TenantDatabaseIsolationTest.php` | 1 test, 26 assertions đạt |
| `composer test` toàn backend | **34 test, 163 assertions đạt** |

Test cách ly tạo dữ liệu chỉ có ở tenant B, xác nhận tenant A truy cập được record của A nhưng nhận 404 với ID của B; cập nhật đơn B từ tenant A không thành công và trạng thái đơn không đổi. File SQLite được tạo trong thư mục tạm ngoài repository và thư mục được dọn sau khi chạy.

### Giai đoạn 6: cart và checkout backend thật

- `7fbe379` — test API cho vòng đời cart, giới hạn tồn kho, giá lấy từ database, tạo đơn, xóa cart, rollback khi thiếu hàng và idempotency.
- `09eb3c7` — sửa phạm vi cache idempotency để phân biệt các cart session; cùng key của hai guest session không còn trả lại response đơn của khách kia.
- `b99e0a3` — checkout thiếu hàng hoặc variant ngừng kinh doanh trả lỗi nghiệp vụ `422` thay vì `500`; transaction rollback giữ nguyên cart và tồn kho.
- `php artisan test tests/Feature/CheckoutCartFlowTest.php`: **5 test, 48 assertions đạt**.
- `composer test` toàn backend sau giai đoạn 6: **39 test, 211 assertions đạt**.

Test checkout gọi API backend trực tiếp và dùng COD; không gọi cổng thanh toán. Test idempotency kiểm tra cả retry cùng session và hai guest session khác nhau dùng cùng key.

## Điểm còn cần hoàn thiện hoặc xác nhận

1. **PostgreSQL chưa được kiểm chứng runtime.** Test tenancy hiện xác nhận việc chuyển đổi giữa các SQLite database file. Nó không chứng minh cách ly PostgreSQL schema hoặc `search_path`; cần môi trường PostgreSQL test cô lập nếu muốn kết luận cho cấu hình production.
2. **Chính sách quyền staff chưa đồng nhất rõ giữa backend và frontend.** `backend/config/tenant_permissions.php` cấp staff một số quyền ghi như `products.create`, `products.update`, `orders.update_status`, `media.upload`; `frontend/src/components/admin/AdminAccessProvider.tsx` hiện chỉ gán mặc định các quyền xem. Cần chốt quyền nghiệp vụ mong muốn rồi đồng bộ API, UI và test.
3. **Chưa có E2E chạy UI với backend thật.** Playwright hiện mock API. Backend có feature tests riêng, nhưng chưa có luồng browser đăng nhập thật, tạo staff thật và xác nhận request trái quyền bị API từ chối.
4. **Ma trận phân quyền chưa bao phủ mọi endpoint/tài nguyên.** Test mới tập trung staff management, một số API super admin, và product/order isolation qua SQLite; chưa kiểm tra mọi tổ hợp role × endpoint hoặc mọi IDOR có thể có.
5. **Tra cứu đơn công khai cần đánh giá bảo mật.** `GET /orders/{orderNumber}` hiện là route công khai và trả object đơn có thông tin liên hệ/địa chỉ. Mã đơn hiện có entropy ngắn; nên cân nhắc token tra cứu đủ ngẫu nhiên hoặc response công khai tối thiểu trước khi triển khai rộng.
6. **Concurrency chưa được kiểm chứng.** Test idempotency gửi request tuần tự; chưa mô phỏng hai checkout đồng thời hoặc kiểm tra khóa tồn kho với PostgreSQL. SQLite không chứng minh hành vi row lock production.
7. **Các nhánh checkout chưa bao phủ hết:** cart rỗng/không tồn tại, nhiều dòng hàng, giá lẻ và làm tròn, product bị ẩn nhưng variant còn active, thao tác cart khác session, callback thanh toán và tra cứu đơn. Payment gateway không được gọi trong test.
8. **Cảnh báo môi trường frontend trong Playwright không làm test thất bại:** Next.js báo convention `middleware` đã deprecated và nhận diện `package-lock.json` ngoài frontend repo. Nên xử lý riêng khi nâng cấp/cấu hình frontend.

## Trạng thái commit

Các commit kiểm thử giai đoạn 5 nằm trong repository backend; các commit kiểm thử frontend giai đoạn 4 nằm trong repository frontend. Những commit được liệt kê trong note chưa được push.
