# Việc còn lại — refactor envelope `{data, meta}`

> Cập nhật: sau S21 — **hết Giai đoạn 4**. Còn Giai đoạn 5 (S22–S25).
> Trạng thái test hiện tại: backend **259 pass / 1518 assertions**, frontend **19/19 file, 83 test**.

---

## A. Bug production phát hiện khi test DB thật (KHÔNG do refactor)

Đây là lỗi có sẵn, test SQLite in-memory không bắt được.

### A1. ✅ ĐÃ SỬA (commit `fc1b4d7`) — `GET /api/products/{id}/reviews` trả 500 trên PostgreSQL
- **Nguyên nhân gốc**: `TenantReviewController::index` và `TenantAdminReviewController::index` eager-load
  `customer:id,first_name,last_name`, nhưng bảng `customers` **không có** `first_name`/`last_name`
  (chỉ có `name`, `email`, `phone`, `gender`, `default_address`, `loyalty_points`, `customer_account_id`).
- **Đã kiểm chứng**: tạo 1 review trong transaction rồi rollback →
  `SQLSTATE[42703]: column "first_name" does not exist`.
- **Tại sao test không bắt**: SQLite chấp nhận select cột không tồn tại (trả NULL) thay vì lỗi.
- **Ảnh hưởng đã xảy ra**: storefront product detail (khối đánh giá) và admin reviews list đều 500
  **khi có ≥1 review**.
- **Đã sửa**: `customer:id,name` ở cả 2 controller; `CustomerSummaryResource` chỉ xuất attribute
  thực sự đã load (tránh một loạt `null` giả); FE đổi sang `customer.name`.

### A2. ✅ ĐÃ SỬA (commit `f84ff6e`) — Bảng `invoices` không tồn tại trong schema tenant
- **Nguyên nhân gốc**: `App\Models\Invoice` **không** override `getConnectionName()`,
  nên nó là model **tenant**. Nhưng migration tạo bảng lại nằm ở `database/migrations/`
  (**central**) → bảng chỉ tồn tại ở schema `public`.
- **Đã kiểm chứng** trên 5 tenant thật: tất cả `invoices=0` trước khi sửa;
  `GET /api/admin/invoices` → 500 `relation "invoices" does not exist`.
- **Đã sửa**: thêm `database/migrations/tenant/2026_11_26_000002_create_invoices_table.php`
  (có `Schema::hasTable` guard, cột khớp tuyệt đối bản central, **không** thêm FK cho
  `order_id` để không đổi tập payload hợp lệ).
- **Đã chạy**: `php artisan tenants:migrate --force` → cả 5 schema tenant có bảng.
  Verify end-to-end trên PostgreSQL thật: GET/POST đều chạy, bản ghi hiện trong index.
- **Regression test**: `InvoiceSchemaPlacementTest` (3 test) — test SQLite che mất lỗi này
  nên nó kiểm tra model không pin central + có migration tenant, thay vì chỉ dựa vào schema runtime.
- **Migration central giữ nguyên**: rule deploy cấm drop bảng trong cùng release đổi code.

### A3. 🟡 Comment trong code sai về `cache.serializable_classes`
- `TenantProductController.php` và `DashboardController.php` ghi
  "`config('cache.serializable_classes') === false`", nhưng thực tế là **allowlist 3 class**
  (`config/cache.php:134-139`). *Rule* (cache phải là plain array) vẫn đúng, chỉ comment sai.
- **Hướng sửa**: cập nhật comment. Sẽ sửa khi refactor 2 controller đó (S21, S13).

### A4. 🔴 FE inventory gửi payload sai hoàn toàn (đã sửa phần gửi)
- FE gửi `{ inventory_level_id, quantity }`, backend cần
  `{ location_id, variant_id, qty, type }` → **mọi lần điều chỉnh tồn đều 422**.
- **Đã sửa**: `admin/inventory/page.tsx` gửi đúng body.
- FE cũng đọc `product_name`/`sku`/`location_name` — **backend chưa bao giờ trả** 3 field này.
  Đã đổi sang `variant.sku` / `location.name` (thật sự có trong Resource).

### A5. 🟡 `/admin/inventory/levels` không trả danh sách `locations`
- FE cần dropdown chọn kho, đọc `data.locations`, nhưng backend **không gửi**.
  → dropdown luôn rỗng, chỉ lọc được "tất cả".
- **Chưa sửa** (sẽ là thay đổi hành vi/thêm dữ liệu). Hướng: thêm `meta.locations`
  = danh sách `LocationResource` trong `InventoryController::levels`. FE đã đọc `unwrapMeta().locations`
  nên chỉ cần bổ sung backend là chạy.

### A6. 🟡 `InventoryService::adjustInventory` cho phép số dư âm
- `qty` nhận số âm và `available = on_hand - committed` có thể âm, không có guard.
  Test hiện tại không phủ. **Chưa sửa** (thay đổi hành vi nghiệp vụ — cần bạn xác nhận).

---

## B. Refactor envelope — các bước CHƯA làm

### Giai đoạn 2 — ✅ HOÀN TẤT (S1–S10)

### Giai đoạn 3 — ✅ HOÀN TẤT (S11–S16)

### Giai đoạn 4 — ✅ HOÀN TẤT (S17–S21)

### Giai đoạn 5 — gate & dọn dẹp (chưa làm)
| Bước | Nội dung |
|---|---|
| **S22** | Xoá toàn bộ fallback FE `x ?? y ?? z` sau khi mọi module đã bọc. Chạy `npm run lint`, `tsc --noEmit`, `npm test`, `npm run build`. |
| **S23** | Repo-wide Pint (hiện ~50 file đỏ). Chia **8 commit nhỏ** theo thư mục. |
| **S24** | Thêm `./vendor/bin/pint --test` vào `.github/workflows/deploy.yml`. |
| **S25** | Docs: `backend/docs/refactor-conventions.md` (mới), `README.md` mục "Response envelope", `docs/AGENT_CONTEXT.md`, `frontend/docs/AGENT_CONTEXT.md`. |

---

## D. Test audit (skill `test-audit`)

Đã chạy **Campaign** trên toàn bộ `tests/`. Kết quả: **262 → 251 test**, 1521 → 1484 assertion,
−336/+58 dòng (thuần test). Tất cả xanh, Pint sạch.

**Blocker đã gặp**: không có coverage driver (`xdebug`/`pcov` đều không có, `php artisan test --coverage`
→ "driver not available"). Vì không đo được coverage, mỗi lần xoá đều dựa trên nguyên tắc
*"name a stronger keeper"* của skill thay vì số liệu coverage delta.

**Đã xoá**: 2 file (`InventoryAndOrderApiTest`, `OperationsApiTest`) + 7 test lẻ
(CatalogApi ×1, CategoryContract ×2, TenantAccessFlow ×3, + 2 test tautology).

**Đã port trước khi xoá** (không mất contract): order side-effect cancelled/returned,
staff role cho `fulfillments.update_status` và `inventory.adjust`, staff 403 cho
discounts/invoices, customer `search`/`has_orders`, owner-membership survives 422.

**Đã sửa một assertion vô nghĩa**: `CategoryContractTest` destroy dùng fixture 2 cấp nên
`assertSame($root->parent_id, ...)` chỉ là `assertNull` — nay là 3 cấp, thật sự chứng minh reparent.

**Gate**: đã thêm mục "Test rules" vào `AGENTS.md`.

**Còn nên làm (chưa làm)**:
- `SuperAdminAccessTest::test_invalid_bearer_token_*` gần như trùng `test_unauthenticated_*`
  (cùng 3 endpoint, cùng 3×401) — chỉ khác token thiếu vs token hỏng; cả hai đều rơi vào
  cùng guard `auth:sanctum`. Cân nhắc gộp.
- `MediaApiTest::test_media_can_be_assigned_as_a_product_thumbnail` là subset của
  `test_product_gallery_supports_multiple_images_and_thumbnail_switch` (chỉ giữ
  `assertDatabaseHas product_images` là duy nhất).
- 7 duplicate mức "medium" (assertion trùng nhưng keeper không assert literal message) —
  xoá được nếu bạn coi message tiếng Việt là không-phải-contract.
- Cài coverage driver (xdebug/pcov) để lần audit sau có baseline thật.

---

## C. Việc kỹ thuật đã ghi nhận nhưng chưa xử lý

| # | Việc | Lý do chưa làm |
|---|---|---|
| C1 | **S24 — CI gate Pint**: đã thêm bước `Lint (Pint)` vào `.github/workflows/deploy.yml` trong working tree, **nhưng chưa commit** vì file đó đang có WIP của bạn (permissions, timeout, pin SHA, environment). | Cần bạn commit phần harden CI trước, rồi tôi tách dòng Pint thành commit riêng — hoặc bạn tự thêm dòng: `run: ./vendor/bin/pint --test app bootstrap config database routes tests`. |
| C2 | **`routes/api.php` chưa Pint-sạch** (`statement_indentation`) | Lỗi có sẵn từ trước, nhưng file đang chứa route webhook BankHub (WIP). Pint sửa indent sẽ trộn vào WIP. Format sau khi BankHub được commit. |
| C3 | **`config/services.php`** có block `sepay_bank_hub` (WIP) | Không commit cùng style pass. |
| C4 | **`app/Models/Order.php`** có quan hệ `bankHubPayment()` (WIP) | Không commit cùng style pass. |
| C5 | **`DashboardController`** vẫn trả payload phẳng `{tenant, kpis, ...}` | Chưa bọc `{data}` vì FE đọc thẳng `data.kpis`. Cần bước riêng khi chạm admin dashboard. |
| C6 | **S0.3 route binding alignment** | `route:list` hiển thị placeholder nên URI trong danh sách route đổi; lợi ích chỉ thẩm mỹ. Chỉ áp implicit binding ở nơi tên route đã khớp. |
| C7 | Frontend `adminRows`/`adminPageInfo` chưa gom sang `apiEnvelope.ts` | Chúng đã tương thích `{data, meta}`; gom là refactor thuần, không cấp thiết. |

---

## D. Việc đã xong (để đối chiếu)

| Bước | Nội dung | Commit backend | Commit frontend |
|---|---|---|---|
| S0.1 | `ApiResponse` helper + `AssertsJsonShape` trait + `apiEnvelope.ts`/`apiTypes.ts` | `642d537` | `fe7d5ca` |
| S0.2 | `pint.json` + `composer lint/format` | `ca0d1c2` | — |
| S0.4 | `IdempotencyMiddleware::CACHE_VERSION = 2` | `4085f24` | — |
| S1 | Locations | `eba66d4` | — (FE dùng `adminRows` vốn đã đúng) |
| S2 | Attributes | `2e96d42` | `bdde7c6` |
| (fix) | `vitest.config.mts` pin `NODE_ENV=test` (44 test đỏ có sẵn) | — | `cbb46a2` |
| S3 | Discounts | `91baccb` | — (FE không đọc body) |
| S4 | Invoices | `75d23eb` | — (chưa có trang) |
| S5 | Fulfillments + `OrderResource`/`OrderItem`/`OrderReturn`/`CustomerSummary` | `843b17e` | — |
| S6 | Reviews (+ fix A1 `first_name`) + `MediaResource`/`ReviewImageResource`/`ReviewResource` | `fc1b4d7` | `4f29804` |
| S7 | Media + `ProductImageResource` | `52f2db0` | `68cef96` |
| S8 | Inventory + `InventoryLevelResource`/`ProductVariantSummaryResource` (+ fix A4) | `89a8316` | `e7ec136` |
| S9 | Returns | `c1b8995` | — (FE chỉ đọc trong order detail) |
| S10 | Staff + `StaffResource` | `4308fa8` | `9bf0cf5` |
| S11 | Superadmin + `TenantResource`/`PlanResource`/`SubscriptionResource`/`UserResource` | `13ce8f3` | `91340c1` |
| S12 | Customers admin + `CustomerResource` | `73088d9` | `ad2968e` |
| S13 | Customer account & OTP + `CustomerAccountResource` | `5df8a7b` | `b63e124` |
| S14 | Auth + Subscription + AppInstall + 7 FormRequest | `874de33` | `5942e3f` |
| S15 | Site pages + TenantInfo + BankHub | `9996476` | `ca2dcfd` |
| S16 | Webhook — chỉ verify giữ phẳng, không commit | — | — |
| S17 | Categories + `CategoryResource` | `5a4b086` | `c692873` |
| S18 | Cart + `CartResource`/`CartItemResource`/`ProductResource`/`ProductVariantResource` | `bae1865` | `7a70c24` |
| S19 | Orders + Checkout | `8389857` | `18e0c53` |
| S20 | Products admin + `ProductVariantService` | `4f9a1c0` | `c730860` |
| S21 | Storefront products | `09e1c9d` | `51d5e7a` |
| (fix) | Invoices: migration tenant cho bảng `invoices` (+ fix A2) | `f84ff6e` | — |

---

## E. Cách verify với DB thật (đã dùng)

```powershell
# tunnel
.\mo-tunnel-db.bat            # 127.0.0.1:6432

# read-only: shape envelope
php artisan tinker --execute="require 'storage/refactor/verify-real-db.php';"

# read-only: kiểu decimal/int thật của PostgreSQL
php artisan tinker --execute="require 'storage/refactor/verify-types-real-db.php';"

# write + rollback: kiểm tra shape của POST thật rồi hoàn tác
php artisan tinker --execute="require 'storage/refactor/verify-write-real-db.php';"

# kiểm tra bảng invoices tồn tại ở schema nào
php artisan tinker --execute="require 'storage/refactor/check-invoices-schema.php';"

# tái hiện A1 (review 500)
php artisan tinker --execute="require 'storage/refactor/verify-review-row.php';"
```

Scripts nằm trong `backend/storage/refactor/` (không commit). Tenant có dữ liệu: `pools5hugjcudxoc`.
