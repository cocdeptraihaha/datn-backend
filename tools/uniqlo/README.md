# UNIQLO VN demo data tools

Bộ công cụ lấy dữ liệu thời trang thật từ các trang công khai UNIQLO Việt Nam cho demo phi thương mại DATN. Product Owner đã xác nhận quyền thu thập tự động và dùng lại ảnh chính thức trong phạm vi demo. Chỉ dùng trang công khai và ảnh chính thức qua HTTPS, kiểm tra `robots.txt`, chạy tuần tự có cache và dừng ngay khi bị từ chối truy cập; không bỏ qua giới hạn, không dùng cookie, secret, `.env`, tài khoản hay dữ liệu cá nhân.

Các tệp trong thư mục này:

| Tệp | Vai trò |
|---|---|
| `select-uniqlo.mjs` | Duyệt listing công khai + sitemap, chọn 75 mẫu (5 mẫu mỗi danh mục con), ghi `selection.json` và `reserves.json` |
| `detail.mjs` | Đọc PDP SSR + API biến thể công khai, ghi `items/<slug>.json`; có cache, chạy tiếp và lệnh `verify` |
| `media.mjs` | Điều phối `download` ảnh chính thức và `catalog` dựng catalog gốc; `all` chạy cả hai |
| `media-download.mjs` | Tải ảnh gốc vào `cache/media`, tạo WebP trong `ready/products` và `ready/gallery`, ghi manifest |
| `media-catalog.mjs` | Dựng catalog gốc, 20 ảnh danh mục, banner và hero từ manifest cùng hai PNG hero gốc đã duyệt; không truy cập mạng |
| `enrich.mjs` | Bổ sung `gallery`, `compareAtPrice`, `colorLabel` và mô tả cho catalog đã có; chạy trước `media-curate.mjs` |
| `media-curate.mjs` | Chốt banner curated từ `ready/gallery` theo SHA prefix cố định và crop hero 4:3 từ PNG gốc đã duyệt; cập nhật báo cáo, không sửa catalog hay enrich-report; chạy sau `enrich.mjs` |

## Điều kiện

- Chạy lệnh từ `backend/`.
- Node.js đã cài; `detail.mjs` và các tool media (`media-download`, `media-catalog`, `media-curate`) dùng `sharp` từ `frontend/node_modules` nên frontend phải được cài dependency.
- Hai ảnh PNG hero đã duyệt phải có sẵn tại `backend/storage/app/fashion-demo/originals/nep-studio.png` và `backend/storage/app/fashion-demo/originals/nhip-daily.png`. Các tool chỉ đọc và không ghi đè các ảnh này.
- `enrich.mjs` chỉ dùng thư viện chuẩn của Node, không cần mạng và không cần `sharp`.
- Không đưa mật khẩu, khóa R2, token hay `.env` vào mã nguồn, tài liệu hoặc báo cáo.

## Chính sách truy cập

- Chỉ đọc trang sản phẩm, API biến thể và ảnh công khai trên `www.uniqlo.com` / `image.uniqlo.com` qua HTTPS.
- Kiểm tra `robots.txt`, chạy tuần tự, có delay và cache; dừng ngay khi gặp 401/403/429/451, robots disallow hoặc phản hồi HTML.
- Không dùng cookie, tài khoản, token, `.env`, secret; không thử vượt giới hạn truy cập.
- Không ghi DB, R2, Git hay vault trong các tool này.

## Thứ tự chạy thật

Điều kiện trước: hai ảnh PNG hero đã duyệt nằm đúng chỗ tại `backend/storage/app/fashion-demo/originals/nep-studio.png` và `backend/storage/app/fashion-demo/originals/nhip-daily.png`.

Chạy từ `backend/`:

```sh
# 1. Chọn 75 mẫu thật, 5 mẫu mỗi danh mục con
node tools/uniqlo/select-uniqlo.mjs

# 2. Kiểm tra 5 mẫu trước, rồi lấy toàn bộ 75 mẫu
node tools/uniqlo/detail.mjs pilot
node tools/uniqlo/detail.mjs run

# 3. Tải ảnh chính thức, tạo WebP và dựng catalog gốc + ảnh danh mục + banner/hero
node tools/uniqlo/media.mjs all

# 4. Bổ sung gallery, compareAtPrice, colorLabel và mô tả (không truy cập mạng)
node tools/uniqlo/enrich.mjs

# 5. Chốt banner curated từ gallery và crop hero 4:3 từ PNG gốc đã duyệt
node tools/uniqlo/media-curate.mjs
```

- `media.mjs all` chỉ dựng catalog khi đủ 75 mẫu và hai PNG hero gốc tồn tại. Nếu ảnh chưa tải xong, chạy tiếp bằng:

```sh
node tools/uniqlo/media.mjs download --partial
```

- `media-curate.mjs` đọc `ready/catalog.json` (đã enrich), `cache/media/manifest.json` và `ready/media-report.json`, chọn đúng 5 ảnh gallery curated cho mỗi shop theo SHA prefix cố định, ghi `ready/banners/<shop>/{promo1,promo2,look1,look2,look3}.webp` và `ready/banners/<shop>/hero.webp` 1600×1200 (4:3, crop phải) từ PNG gốc, rồi cập nhật `ready/media-report.json` và `cache/media/assembly-report.json` (nếu có). Tool không sửa `ready/catalog.json`, `ready/enrich-report.json`, `items/`, `originals/` hay `gallery/`, không truy cập mạng; chạy `--dry-run` để kiểm tra trước. Nếu thiếu PNG gốc hoặc một prefix gallery không khớp đúng một tệp, tool dừng với lỗi.
- `enrich.mjs` chỉ chạy sau khi `ready/catalog.json` và `cache/media/manifest.json` đã hoàn tất. Chạy lại `media.mjs catalog` sẽ dựng lại catalog gốc và làm mất phần enrich; khi đó chạy lại `enrich.mjs` rồi `media-curate.mjs`.
- Xem danh sách SHA prefix curated hiện hành bằng `node tools/uniqlo/media-curate.mjs --help`.

## Hợp đồng dữ liệu

### `storage/app/uniqlo-vn/selection.json`

Mảng 75 dòng, đúng 5 dòng mỗi danh mục con trong `tools/fashion/lib/constants.mjs`:

```json
{
  "slug": "e422992-000",
  "name": "Áo Thun Cổ Tròn",
  "category": "ao-thun-ngan-tay",
  "url": "https://www.uniqlo.com/vn/vi/products/E422992-000/00"
}
```

### `storage/app/uniqlo-vn/items/<slug>.json`

Mỗi mẫu có `slug`, `name`, `category`, `url`, `description`, `material`, `sourceId` và mảng `variants`. Mỗi biến thể có `sku` ổn định, `color` dạng `"Xám đậm (COL08)"`, `hex` dạng `#RRGGBB`, `size`, `price` VND nguyên, `stock` demo 0 hoặc dương, `imageUrl` chính thức và các trường nguồn như `basePrice`, `colorLabelVi`, `colorDisplayCode`.

`basePrice` là giá gốc; `price` là giá hiện tại. Tồn kho demo không phản ánh số lượng hàng thật.

### `storage/app/uniqlo-vn/cache/media/manifest.json`

`manifest.products[<slug>]` chứa `colors` và `gallery`. Mỗi entry gallery có `url`, `kind`, `status`, `sourceSha256` và `webpRelative` (đường dẫn tương đối trong `ready/`). `enrich.mjs` chỉ đọc manifest, không tải lại ảnh.

### `storage/app/uniqlo-vn/ready/catalog.json`

Catalog do `media-catalog.mjs` dựng và `enrich.mjs` bổ sung; `media-curate.mjs` không sửa tệp này mà chỉ hoàn thiện banner/hero và báo cáo.

```json
{
  "categories": [{ "slug": "...", "name": "...", "parent": null, "image": "categories/<slug>.webp" }],
  "products": [
    {
      "slug": "...",
      "name": "...",
      "category": "...",
      "description": "...",
      "material": "...",
      "variants": [
        { "sku": "...", "color": "...", "hex": "#RRGGBB", "size": "...", "price": 293000, "stock": 14, "image": "products/<slug>/<color>.webp" }
      ]
    }
  ],
  "banners": { "nep-studio": ["..."], "nhip-daily": ["..."] }
}
```

Sau `enrich.mjs` và `media-curate.mjs`, catalog có thêm:

| Trường | Kiểu | Ý nghĩa |
|---|---|---|
| `products[].gallery` | `string[]` | Ảnh phụ chung `/sub/` của mẫu, đường dẫn tương đối trong `ready/`, đã loại ảnh màu chính và trùng SHA-256 |
| `variants[].compareAtPrice` | `number \| null` | `basePrice` khi lớn hơn `price`; ngược lại `null` |
| `variants[].colorLabel` | `string` | Nhãn màu tiếng Việt từ nguồn, ví dụ `"Xám đậm (08)"`, không kèm hậu tố slug |
| `products[].description` | `string` | Chỉ sinh khi mô tả nguồn rỗng; nếu nguồn có mô tả thì giữ nguyên |

`hex` vẫn giữ nguyên để phân biệt các màu cùng tên ở các sản phẩm khác nhau. Trong một sản phẩm, cùng `colorLabel` luôn đi với cùng `hex`.

Tất cả đường dẫn ảnh trong catalog (`categories/`, `products/`, `gallery/`, `banners/`) là đường dẫn tương đối so với thư mục chứa catalog (với quy trình thật là `storage/app/uniqlo-vn/ready/`). `media-curate.mjs` ghi `ready/banners/<shop>/hero.webp` (hero 4:3 từ PNG gốc đã duyệt) và 5 banner curated từ `ready/gallery/`; báo cáo `ready/media-report.json` ghi lại nguồn banner, prefix gallery, kiểm tra crop hero và việc catalog/enrich-report không đổi.

## `enrich.mjs`

```sh
node tools/uniqlo/enrich.mjs [options]
```

| Tùy chọn | Mô tả |
|---|---|
| `--base-dir <dir>` | Thư mục gốc dữ liệu, mặc định `backend/storage/app/uniqlo-vn` |
| `--dry-run` | Kiểm tra và tính thay đổi nhưng không ghi tệp |
| `--quiet` | Không in tóm tắt |
| `--json` | In tóm tắt dạng JSON |
| `--help`, `-h` | Hiện trợ giúp |

### Việc enrich làm

1. Đọc `selection.json`, toàn bộ `items/<slug>.json`, `cache/media/manifest.json` và `ready/catalog.json`.
2. Với mỗi sản phẩm, lấy các entry gallery có URL chứa `/sub/`, loại URL ảnh màu chính, loại entry lỗi, khử trùng theo `sourceSha256`, rồi ghi đường dẫn `webpRelative` vào `products[].gallery`.
3. Với mỗi biến thể, gán `compareAtPrice` và `colorLabel` từ item gốc.
4. Với sản phẩm có `description` nguồn rỗng, sinh mô tả tiếng Việt từ dữ liệu thật: tên, danh mục, chất liệu, số màu thực tế và khoảng size thực tế. Không suy diễn tính năng hay số liệu bán hàng. Bản sinh là tất định và ghi đè `description` trong catalog ở mỗi lần chạy khi nguồn vẫn rỗng.
5. Kiểm tra toàn bộ catalog trước khi ghi. Nếu có lỗi, catalog không bị sửa.
6. Ghi đè `ready/catalog.json` bằng tệp tạm rồi đổi tên (atomic). Nếu nội dung không đổi, không ghi lại catalog.
7. Ghi báo cáo `ready/enrich-report.json`, gồm nguồn, số lượng, danh sách mô tả đã sinh kèm provenance, lỗi và cảnh báo.

### Kiểm tra bắt buộc

- `selection.json` có đúng 75 dòng, đúng 5 mẫu mỗi danh mục con.
- Catalog có đúng 75 sản phẩm, đúng 5 mẫu mỗi danh mục con; tập slug khớp selection.
- Mỗi sản phẩm có tập SKU khớp chính xác với `items/<slug>.json`, không thiếu, không thừa.
- Không trùng SKU toàn catalog; không trùng `sourceId` giữa các item.
- `name`, `category`, `material`, `description` (khi nguồn có), `price`, `stock`, `size`, `hex` khớp item.
- `color` catalog phải bằng màu nguồn hoặc chỉ thêm hậu tố `" · <slug>"` do catalog gốc thêm khi trùng tên màu khác hex.
- `gallery` chỉ chứa đường dẫn `.webp` tương đối, an toàn trong `ready/`.
- Manifest phải hoàn tất (`complete`, không còn `pendingItems`/`itemErrors`).

Khi kiểm tra thất bại, lệnh trả mã thoát `1`, không sửa `catalog.json`, và vẫn ghi báo cáo lỗi (trừ `--dry-run`).

### Idempotent và nguồn bất biến

- Chạy lại nhiều lần cho ra catalog giống hệt từng byte; lần hai báo `catalogChanged: false`.
- `selection.json`, `items/*.json` và manifest chỉ được đọc, không bị ghi.
- Mô tả sinh tự động là tất định từ dữ liệu nguồn; chạy lại không đổi nội dung.
- Không ghi DB, R2, Git, vault hay thư mục của worker khác.

## Báo cáo

`ready/enrich-report.json` gồm:

- `inputs`: các tệp đã đọc.
- `counts`: số sản phẩm, biến thể, SKU, model ID, số mẫu mỗi danh mục, thống kê gallery, số biến thể có `compareAtPrice`/`colorLabel`, danh sách mô tả đã sinh.
- `descriptionsFilled[].provenance`: danh mục, chất liệu đã làm sạch, số màu, số size, khoảng size và các trường nguồn đã dùng.
- `errors`, `warnings`, `sourceMutated: false`.

## Nhập vào SQLite cô lập

Chạy trong `backend/`. Lệnh `fashion:import` không đọc/ghi database đang cấu hình; nó tạo bộ SQLite riêng ở `storage/app/fashion-platform/` (hoặc `--database-directory=`) và từ chối môi trường không phải `local`/`testing` hoặc driver không phải `sqlite`. Biến môi trường tiến trình thắng `.env`; chạy `php artisan config:clear` để chắc chắn không dùng config cache cũ.

```powershell
php artisan config:clear

$env:APP_ENV = 'local'
$env:APP_URL = 'http://localhost:8000'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = ':memory:'
$env:DB_URL = '(null)'
$env:TENANCY_TEMPLATE_CONNECTION = 'sqlite'
```

Sau đó:

```powershell
# Kiểm tra catalog, ảnh và cấu hình R2 hiện có mà không ghi gì:
php artisan fashion:import --dry-run --catalog=storage/app/uniqlo-vn/ready/catalog.json --r2

# Mật khẩu demo lấy từ DATN_FASHION_PASSWORD hoặc DATN_DEMO_PASSWORD (12-72 ký tự);
# không đặt thì lệnh hỏi ẩn. Không in, không lưu mật khẩu.
$env:DATN_FASHION_PASSWORD = '<mật-khẩu-demo-12-72-ký-tự>'
php artisan fashion:import --catalog=storage/app/uniqlo-vn/ready/catalog.json --r2
```

- `--r2` dùng cấu hình disk `r2` hiện có của bucket (`R2_*` trong `.env` hoặc biến môi trường tiến trình); không ghi khóa, token hay endpoint bí mật vào tài liệu, mã nguồn hay báo cáo. Bỏ `--r2` để dùng media public cục bộ.
- Catalog `ready/catalog.json` tham chiếu ảnh tương đối trong `storage/app/uniqlo-vn/ready/` (`categories/`, `products/`, `gallery/`, `banners/`).
- Chi tiết hợp đồng, thay đổi ghi nhận, phương án R2 và danh sách tài khoản demo: xem [`backend/docs/fashion-demo.md`](../../docs/fashion-demo.md). Không chạy lệnh nhập thật khi chưa được duyệt.

## Chạy và kiểm tra storefront local

Sau khi đã nhập vào bộ SQLite cô lập, chạy từ thư mục `DATN/` (không phải `backend/`):

```powershell
# Khởi động API 127.0.0.1:8000 và Next.js 127.0.0.1:3000 (tiến trình ẩn)
powershell -NoProfile -ExecutionPolicy Bypass -File .\tools\fashion-qa\start-fashion-demo.ps1

# Tùy chọn cổng khác hoặc dừng đúng tiến trình do lần chạy này khởi động
powershell -NoProfile -ExecutionPolicy Bypass -File .\tools\fashion-qa\start-fashion-demo.ps1 -ApiPort 8010 -FrontendPort 3010
powershell -NoProfile -ExecutionPolicy Bypass -File .\tools\fashion-qa\start-fashion-demo.ps1 -Stop
```

Script launcher chỉ khởi động khi đã có `backend/storage/app/fashion-platform/.datn-fashion-platform.json` và ba tệp SQLite cô lập; nó không tạo DB, không chạy import, không sửa `.env`, không dừng tiến trình lạ và từ chối khi cổng đang bận hoặc Next.js còn lock sống. Laravel được chạy bằng `php -d variables_order=EGPCS artisan serve --host=127.0.0.1 --port=<port> --no-reload --tries=1` cùng biến môi trường SQLite/local/CORS và đường dẫn cache Laravel riêng cho từng lần chạy. Log và state nằm trong thư mục tạm của hệ điều hành.

Kiểm tra trực quan và thêm giỏ (Playwright phải có sẵn trong `frontend/node_modules`, script không tự cài gói):

```powershell
node tools\fashion-qa\verify-demo-shops.mjs --port 3000
# Tùy chọn: --out <thư-mục-ảnh>, --timeout <ms>, --browser auto|chromium|edge, --self-check
```

Tool mở `nep-studio.localhost` và `nhip-daily.localhost` tại 390, 768 và 1440 px, chụp ảnh vào `tools/fashion-qa/screenshots/`, kiểm tra tên shop, sản phẩm, ảnh, tràn ngang, rồi thử chọn biến thể còn hàng và thêm vào giỏ ở 1440 px. Tool không đặt đơn, không cài gói và không cần server cho `--self-check`.

## Số liệu thật đã quan sát

Tại checkout hiện tại:

- 75 mẫu, 2.332 SKU, 75 model ID duy nhất, đúng 5 mẫu mỗi danh mục con.
- 12 mẫu có mô tả nguồn rỗng và được sinh mô tả từ chất liệu + số màu + khoảng size.
- 23 sản phẩm có giá khuyến mãi; 659 biến thể có `basePrice > price` và nhận `compareAtPrice`.
- Nguồn item có 371 ảnh `/sub/`; `enrich.mjs` chỉ nhận các entry manifest có `status: "ok"`, nên số thực tế phụ thuộc lần tải ảnh.

Các số này là quan sát theo dữ liệu đã thu thập, có thể đổi nếu nguồn hoặc lần chọn mẫu thay đổi.

## Giới hạn

- `enrich.mjs` không tải ảnh và không tự dựng catalog; phải chạy sau `media.mjs all`. `media-curate.mjs` phải chạy sau `enrich.mjs`, cần hai PNG hero gốc và đủ 5 prefix gallery curated khớp đúng một tệp cho mỗi shop; nếu thiếu hoặc không khớp, tool dừng với lỗi và không sửa catalog/enrich-report.
- Catalog sau enrich cố ý có thêm trường ngoài hợp đồng catalog gốc. `validateCatalogContract` trong `tools/fashion/lib/validate.mjs` sẽ báo trường thừa nếu chạy lại trên catalog đã enrich; đây là chủ ý của bước enrich, không phải lỗi dữ liệu.
- Gallery chỉ lấy ảnh `/sub/`. Các ảnh model/lookbook khác không nằm trong `/sub/` không được đưa vào `gallery`.
- `colorLabel` có thể trùng giữa các sản phẩm khác nhau; `hex` là trường phân biệt. Trong cùng một sản phẩm, nhãn màu không được xung đột hex.
- Mô tả sinh tự động chỉ tóm tắt dữ liệu nguồn, không thay thế mô tả thương mại đầy đủ.
- Không dùng logo, không tạo liên kết gợi ý chính thức, không dùng cho mục đích thương mại. Không lưu hoặc in mật khẩu demo, khóa R2 hay bí mật trong tool, báo cáo hay tài liệu.

## Kiểm tra nhanh

```sh
# Kiểm tra catalog hiện có mà không ghi
node tools/uniqlo/enrich.mjs --dry-run --json

# Kiểm tra banner curated và hero 4:3 mà không ghi
node tools/uniqlo/media-curate.mjs --dry-run

# Kiểm tra item khớp cache nguồn
node tools/uniqlo/detail.mjs verify

# Chạy enrich thật rồi chốt banner/hero curated
node tools/uniqlo/enrich.mjs
node tools/uniqlo/media-curate.mjs
```
