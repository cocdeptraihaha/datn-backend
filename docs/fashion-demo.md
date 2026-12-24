# Fashion demo: dữ liệu UNIQLO VN, `fashion:import` và QA local

Lệnh `php artisan fashion:import` tạo hai shop **NẾP Studio** (`nep-studio`) và **NHỊP Daily** (`nhip-daily`) trong bộ SQLite cô lập, nhập catalog thời trang 75 mẫu thật từ `storage/app/uniqlo-vn/ready/catalog.json`, rồi dựng trang Puck qua `App\Services\Fashion\FashionPages`.

Catalog một shop **NHỊP Daily** dùng `banners` chỉ có khóa `nhip-daily` (ví dụ `storage/app/nhip40/ready/catalog.json`, 40 mẫu từ Livostyle) chỉ provisioning và nhập tenant `nhip-daily`, không tạo hay thay đổi NẾP Studio. Lệnh chấp nhận mọi số sản phẩm dương; cấu trúc danh mục vẫn giữ 5 cha, 15 con (3 con mỗi cha) và mỗi con có ít nhất 1 sản phẩm.

## Chuẩn bị dữ liệu thật

Các tool trong `backend/tools/uniqlo/` tạo `ready/catalog.json` từ nguồn UNIQLO VN công khai. Hợp đồng từng bước, chính sách truy cập, cache và mô tả/chất liệu bổ sung nằm ở [`tools/uniqlo/README.md`](../tools/uniqlo/README.md). Hai ảnh PNG hero đã duyệt phải có sẵn tại `backend/storage/app/fashion-demo/originals/nep-studio.png` và `nhip-daily.png`; các tool chỉ đọc và không ghi đè hai ảnh này.

Từ `backend/`:

```sh
node tools/uniqlo/media.mjs all
node tools/uniqlo/enrich.mjs
node tools/uniqlo/media-curate.mjs
```

- `media.mjs all` tải ảnh chính thức (nếu chưa có cache), tạo WebP, dựng `ready/catalog.json`, 20 ảnh danh mục, banner/hero và `ready/media-report.json`; cần `selection.json`, `items/*.json` cùng hai PNG hero gốc. Nếu ảnh tải chưa xong, tiếp tục bằng `node tools/uniqlo/media.mjs download --partial`.
- `enrich.mjs` bổ sung `gallery`, `compareAtPrice`, `colorLabel` và mô tả từ dữ liệu nguồn, ghi `ready/enrich-report.json`; không truy cập mạng. Chạy lại nhiều lần cho kết quả như nhau.
- `media-curate.mjs` chọn 5 ảnh gallery curated cố định cho mỗi shop theo SHA prefix, crop hero 4:3 1600×1200 (crop phải) từ PNG gốc đã duyệt, ghi `ready/banners/<shop>/{hero,promo1,promo2,look1,look2,look3}.webp` và cập nhật `ready/media-report.json`. Tool không sửa `ready/catalog.json` hay `ready/enrich-report.json`, không truy cập mạng; kiểm tra trước bằng `node tools/uniqlo/media-curate.mjs --dry-run`. Nếu chạy lại `media.mjs catalog`, phải chạy lại `enrich.mjs` rồi `media-curate.mjs`.

## Hợp đồng dữ liệu

`storage/app/uniqlo-vn/ready/catalog.json` là một object JSON:

```json
{
  "categories": [
    {"slug": "ao-thuong-ngay", "name": "Áo thường ngày", "parent": null, "image": "categories/ao-thuong-ngay.webp"},
    {"slug": "ao-thun-ngan-tay", "name": "Áo thun ngắn tay", "parent": "ao-thuong-ngay", "image": "categories/ao-thun-ngan-tay.webp"}
  ],
  "products": [
    {
      "slug": "e470143-000",
      "name": "Áo Thun Vải Dệt Mềm Giả Lông Cừu Cổ Tròn",
      "category": "ao-thun-ngan-tay",
      "description": "Mô tả sản phẩm",
      "material": "Chất liệu nguồn",
      "gallery": ["gallery/<sha256>.webp"],
      "variants": [
        {"sku": "E470143-000-COL79-SMA002", "color": "Tím đậm (COL79)", "colorLabel": "Tím đậm (79)", "hex": "#643D62", "size": "XS", "price": 293000, "compareAtPrice": 391000, "stock": 0, "image": "products/e470143-000/tim-dam-col79.webp"}
      ]
    }
  ],
  "banners": {
    "nep-studio": ["banners/nep-studio/hero.webp", "banners/nep-studio/promo1.webp", "banners/nep-studio/promo2.webp", "banners/nep-studio/look1.webp", "banners/nep-studio/look2.webp", "banners/nep-studio/look3.webp"],
    "nhip-daily": ["banners/nhip-daily/hero.webp", "banners/nhip-daily/promo1.webp", "banners/nhip-daily/promo2.webp", "banners/nhip-daily/look1.webp", "banners/nhip-daily/look2.webp", "banners/nhip-daily/look3.webp"]
  }
}
```

- Mọi đường dẫn ảnh trong catalog là đường dẫn tương đối so với thư mục chứa tệp catalog; với quy trình thật là `storage/app/uniqlo-vn/ready/` (gồm `categories/`, `products/`, `gallery/`, `banners/`). Validator chỉ nhận tệp `.webp` có magic `RIFF...WEBP` nằm trong thư mục đó.
- Thứ tự banner cố định: `hero`, `promo1`, `promo2`, `look1`, `look2`, `look3`. Hero là bản crop 4:3 từ PNG gốc đã duyệt; năm banner còn lại là ảnh gallery curated của từng shop (với `nhip40`, cả 6 banner là ảnh sản phẩm gốc dạng WebP theo `ready/banners/nhip-daily/`).
- `banners` có đúng hai dạng: legacy hai shop với đúng hai khóa `nep-studio` và `nhip-daily`, hoặc catalog một shop NHỊP Daily chỉ có khóa `nhip-daily`; mỗi shop đúng 6 đường dẫn tương đối WebP. Khóa `nep-studio` đơn lẻ hoặc khóa lạ bị từ chối.
- Catalog chấp nhận số sản phẩm dương bất kỳ (40, 75…). Kiểm tra cấu trúc trước khi ghi: ít nhất 1 sản phẩm, đúng 5 danh mục cha, 15 danh mục con (3 con mỗi cha), mỗi danh mục con có ít nhất 1 sản phẩm, SKU duy nhất, `hex` đúng `#RRGGBB`, đủ 6 banner mỗi shop.
- `color` là khóa màu nội bộ (có thể gồm slug sản phẩm để phân biệt hex giữa các sản phẩm); `colorLabel` là nhãn sạch cho người dùng và bắt buộc nếu có mặt. Cùng một `color` nội bộ không được lệch `hex` hoặc `colorLabel`. Khi thiếu `colorLabel`, dùng `color` làm nhãn.
- `gallery` là tùy chọn: mảng đường dẫn ảnh phụ dùng chung cho sản phẩm (không phải ảnh màu chính). `compareAtPrice` là tùy chọn: `null` hoặc số nguyên không âm.
- Ảnh được kiểm tra tồn tại, nằm trong thư mục chứa catalog, giải mã magic WebP, kích thước > 0. Không có ghi nào xảy ra nếu kiểm tra thất bại.
- Trường phụ trong catalog như `imageUrl`, `source`, `meta`, `hexApproximate` được bỏ qua an toàn; importer luôn dùng đường dẫn tương đối và dựng URL media theo kho lưu thực tế (`public` hoặc R2).

## Nhập dữ liệu vào SQLite cô lập

Chạy từ `backend/`. Lệnh từ chối khi `APP_ENV=production`, từ chối driver không phải `sqlite`, và không bao giờ đọc/ghi database đang được cấu hình. Bộ demo nằm riêng ở `storage/app/fashion-platform/` (hoặc `--database-directory=`) cùng marker `.datn-fashion-platform.json`. Nếu `.env` đang trỏ PostgreSQL, đặt biến môi trường trong tiến trình để Laravel dùng SQLite và bỏ qua `DB_URL` cấu hình sẵn (biến môi trường tiến trình thắng `.env`; không cần đọc `.env` hay bí mật). Không ghi mật khẩu hoặc khóa R2 vào tài liệu, mã nguồn hay báo cáo.

PowerShell:

```powershell
# Xóa config cache cũ để biến môi trường bên dưới có hiệu lực.
php artisan config:clear

$env:APP_ENV = 'local'
$env:APP_URL = 'http://localhost:8000'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = ':memory:'
$env:DB_URL = '(null)'
$env:TENANCY_TEMPLATE_CONNECTION = 'sqlite'

# Kiểm tra catalog, ảnh và cấu hình R2 hiện có, không tạo thư mục hay ghi gì:
php artisan fashion:import --dry-run --catalog=storage/app/uniqlo-vn/ready/catalog.json --r2

# Mật khẩu demo lấy từ DATN_FASHION_PASSWORD / DATN_DEMO_PASSWORD;
# nếu không đặt, lệnh hỏi ẩn (12-72 ký tự). Không in hoặc lưu mật khẩu.
$env:DATN_FASHION_PASSWORD = '<mật-khẩu-demo-12-72-ký-tự>'
php artisan fashion:import --catalog=storage/app/uniqlo-vn/ready/catalog.json --r2
```

- `--catalog=storage/app/uniqlo-vn/ready/catalog.json` dùng catalog thật đã chuẩn bị; ảnh được đọc tương đối từ `storage/app/uniqlo-vn/ready/`. Nếu bỏ `--catalog`, lệnh dùng mặc định cũ `storage/app/fashion-demo/catalog.json`.
- Catalog một shop NHỊP Daily dùng cùng lệnh với `storage/app/nhip40/ready/catalog.json`; nên dùng thư mục SQLite riêng như `--database-directory=storage/app/nhip40-platform`. Thư mục đã có marker hai shop legacy vẫn dùng được cho một shop nhưng chỉ tenant `nhip-daily` được provision/ghi.
- `--r2` dùng cấu hình disk `r2` hiện có (`R2_BUCKET`, endpoint/khóa của bucket trong cấu hình hiện hành). Không cung cấp hoặc lưu giá trị khóa trong tài liệu. Bỏ `--r2` để chép media vào `backend/public/fashion-demo-media/...` cục bộ.
- Tùy chọn đường dẫn khác: `--catalog=<duong-dan>/catalog.json --database-directory=<duong-dan>/fashion-platform`.

Kết quả:

- `storage/app/fashion-platform/central.sqlite`, `tenant-nep-studio.sqlite`, `tenant-nhip-daily.sqlite` (chỉ tạo trong thư mục riêng có marker). Catalog một shop chỉ tạo `tenant-nhip-daily.sqlite` cùng central; marker ghi `shops: ["nhip-daily"]`, không tạo NẾP Studio.
- Domain `nep-studio.localhost`, `nhip-daily.localhost` (một shop chỉ `nhip-daily.localhost`).
- Tài khoản legacy: `superadmin@fashion.example.invalid`, `owner.nep-studio@fashion.example.invalid` (owner), `admin.nep-studio@fashion.example.invalid` (admin), `owner.nhip-daily@fashion.example.invalid` (owner), `admin.nhip-daily@fashion.example.invalid` (admin), `multi.shop@fashion.example.invalid` (owner NẾP / admin NHỊP). Một shop chỉ tạo superadmin, owner/admin NHỊP và `multi.shop` (admin NHỊP). Gói `fashion-demo` và subscription active cho chủ shop được chọn.
- Mỗi tenant: 20 danh mục, số sản phẩm theo catalog (75 với UNIQLO legacy, 40 với `nhip40`), biến thể thật với quan hệ `color`/`size` qua `attribute_value_ids` (`variant_attribute_values`), ảnh theo SKU (`product_images.variant_id`) dùng lại cùng media cho các size cùng màu, một thumbnail sản phẩm và ảnh phụ chung (`product_images.variant_id = null, is_thumbnail = false`) nhập một lần cho mỗi sản phẩm.
- Với màu: `AttributeValue.value` giữ khóa `color` nội bộ, `AttributeValue.label` giữ `colorLabel` (fallback `color`), `AttributeValue.color_code` giữ đúng `hex`; `options_summary.color` dùng `colorLabel`. `compareAtPrice` vào `product_variants.compare_at_price`.
- Báo cáo đối tượng tạo mới theo lần chạy ở `storage/app/fashion-platform/import-reports/`.

### Phương tiện ảnh

- Mặc định (không `--r2`): chép WebP vào `backend/public/fashion-demo-media/<shop>/<sha256>.webp`, tạo bản ghi `Media` `disk=public`, URL `APP_URL/fashion-demo-media/...`; chạy server là phục vụ được ngay, không cần `storage:link`.
- `--r2`: dùng cấu hình disk `r2` hiện có (`R2_BUCKET`, endpoint/khóa của bucket) với client AWS SDK (`Aws\S3\S3Client`) để **preupload có giới hạn đồng thời** (mặc định tối đa 8 tệp mỗi lô, `putObjectAsync`) trước khi ghi catalog. Object key `tenants/<shop>/media/fashion/<sha256>.webp`, `ContentType=image/webp`, không gửi `ACL` (không cần public ACL; bucket public qua `R2_PUBLIC_URL`). Tệp đã có bản ghi `Media` `disk=r2` được bỏ qua; mỗi kết quả tải lên được xác minh (HTTP 2xx/ETag), nếu bất kỳ tệp nào lỗi thì dừng trước khi tạo media/catalog của shop (chạy lại an toàn, tệp đã tải lên giữ nguyên). Dedup theo SHA-256 trong phạm vi từng tenant; bản ghi `Media` `disk=r2`, URL từ disk `r2`. Không dùng mạng ngoài khi kiểm thử (test dùng `Storage::fake('r2')` và fake uploader/S3 client).

### Idempotent và giữ sửa tay

Mọi bản ghi danh mục, thuộc tính, giá trị thuộc tính, sản phẩm, SKU, quan hệ thuộc tính, media, ảnh và thumbnail dùng `firstOrCreate`/kiểm tra tồn tại. Chạy lại chỉ bổ sung phần thiếu, không tăng bản ghi, không xóa, không ghi đè tên/giá/ảnh/alt người dùng đã sửa. Chạy lại cũng an toàn cho provisioning (tenant, domain, user, membership, subscription, plan).

### Gọi Puck pages

Sau khi nhập catalog, trong ngữ cảnh tenant của từng shop, lệnh gọi `App\Services\Fashion\FashionPages::build($shopSlug, $bannerUrls)` (resolve lớp qua container Laravel để inject `FashionPageBuilder`/`FashionPagePublisher`):

```php
app(App\Services\Fashion\FashionPages::class)->build($shopSlug, $bannerUrls);
```

`$bannerUrls` là mảng đúng 6 URL tuyệt đối (hoặc URL media đã resolve) theo thứ tự `hero, promo1, promo2, look1, look2, look3`. Lớp `App\Services\Fashion\FashionPages` do worker Puck cung cấp; nếu chưa có, lệnh báo lỗi rõ ràng sau khi catalog đã nhập và có thể chạy lại để tiếp tục dựng trang.

### Template trang chủ NHỊP Daily (`storefront.json`)

- Chỉ áp dụng cho catalog một shop `nhip-daily`. Nếu có tệp `storefront.json` nằm cạnh `catalog.json`, nội dung của nó phải là Puck `published_data` dạng `{root, content, zones}` (hoặc `{root, content}`, khi thiếu `zones` mặc định `[]`) và được dùng làm template thật cho trang chủ `home` của NHỊP Daily; các trang collection, product, about, size-guide và policy vẫn dựng từ `FashionPageBuilder`. Nếu không có tệp, trang chủ dựng mặc định như cũ. Catalog hai shop legacy bỏ qua `storefront.json`.
- Kiểm tra an toàn trước khi ghi catalog: JSON hợp lệ, chỉ gồm `root`, `content`, `zones`; bắt buộc `root` (có `props` object) và `content` (mảng block), `zones` tùy chọn là object; giới hạn kích thước/độ sâu/số block theo `SitePageService`; mọi ảnh tham chiếu phải trỏ tới tệp đã có trong catalog. Tệp lỗi hoặc tham chiếu lạ bị từ chối trước khi import.
- Không dùng `mediaId` số cứng từ template. Ảnh trong template khai báo theo đường dẫn tương đối của catalog hoặc URL trỏ tới đúng tệp catalog (ví dụ `{"mediaPath":"banners/nhip-daily/hero.webp","alt":"..."}`, `{"url":"images/products/<slug>.webp","alt":"..."}` hoặc object `media.url` như tệp `nhip40/ready/storefront.json`); khi import, mỗi tham chiếu được resolve thành `Media` của tenant hiện tại và ghi lại `mediaId` thật. Với `--r2`, URL media là URL R2 cuối cùng sau khi tải lên; không chép URL cũ hoặc ID từ shop khác.
- Template chỉ thay `data` trang `home`; marker `_fashionPages` và quy tắc giữ chỉnh sửa tay của `FashionPagePublisher` vẫn áp dụng như các trang khác. Khi publish, `SitePageService` kiểm tra loại block theo `SitePageService::COMPONENT_TYPES` và `SitePageValidator`; backend đã hỗ trợ `SplitHeroSection` và `CategoryShowcase` cùng media, CTA/href và cấu trúc `GridSection`/`ProductGrid` lồng nhau như `nhip40/ready/storefront.json`.

## Chạy storefront local

Sau khi import, chạy launcher từ thư mục `DATN/` (không phải `backend/`):

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\tools\fashion-qa\start-fashion-demo.ps1

# Tùy chọn cổng khác hoặc dừng đúng các tiến trình do launcher khởi động:
powershell -NoProfile -ExecutionPolicy Bypass -File .\tools\fashion-qa\start-fashion-demo.ps1 -ApiPort 8010 -FrontendPort 3010
powershell -NoProfile -ExecutionPolicy Bypass -File .\tools\fashion-qa\start-fashion-demo.ps1 -Stop
```

Launcher chỉ khởi động khi đã có `backend/storage/app/fashion-platform/.datn-fashion-platform.json` và ba tệp SQLite cô lập; nó không tạo DB, không chạy import, không sửa `.env`, không dừng tiến trình lạ. Từ chối khi cổng đang bận hoặc Next.js còn lock sống; stale lock được để nguyên cho Next.js xử lý. Nó chạy API bằng `php -d variables_order=EGPCS artisan serve --host=127.0.0.1 --port=<ApiPort> --no-reload --tries=1` cùng biến môi trường SQLite/local/CORS và đường dẫn cache Laravel riêng cho từng lần chạy; Next.js chạy bằng `next dev -H 127.0.0.1 -p <FrontendPort>`. Cả hai là tiến trình ẩn; log và state nằm trong thư mục tạm của hệ điều hành.

- Quản trị merchant: `http://localhost:3000` — đăng nhập bằng `owner.nep-studio@fashion.example.invalid` hoặc `owner.nhip-daily@fashion.example.invalid` với mật khẩu demo đã đặt (cổng theo `-FrontendPort` nếu có).
- Super admin: `http://platform.localhost:3000/auth/login`.
- Storefront: `http://nep-studio.localhost:3000` và `http://nhip-daily.localhost:3000`.
- Kiểm tra API: `http://localhost:8000/up` (hoặc `Invoke-WebRequest -Headers @{ Host = 'nep-studio.localhost' } http://127.0.0.1:8000/api/products`).

Kiểm tra trực quan và thêm giỏ bằng Playwright đã cài trong `frontend/node_modules`:

```powershell
node tools\fashion-qa\verify-demo-shops.mjs --port 3000
# Tùy chọn: --out <thu-muc-anh>, --timeout <ms>, --browser auto|chromium|edge, --self-check
```

Tool mở hai storefront ở 390, 768 và 1440 px, chụp ảnh vào `tools/fashion-qa/screenshots/`, kiểm tra tên shop, sản phẩm, ảnh, tràn ngang, rồi thử chọn biến thể còn hàng và thêm vào giỏ ở 1440 px. Tool không cài gói, không đặt đơn; `--self-check` chỉ kiểm tra trình duyệt, không cần server.

## Kiểm thử

```powershell
php artisan test --filter=FashionDemoImportTest
vendor/bin/pint --test app/Services/Fashion/FashionCatalogValidator.php app/Services/Fashion/FashionCatalogImporter.php app/Services/Fashion/FashionMediaStore.php app/Services/Fashion/FashionR2Uploader.php app/Services/Fashion/FashionPlatformProvisioner.php app/Console/Commands/ImportFashionDemo.php tests/Feature/FashionDemoImportTest.php
```

Test legacy dựng fixture riêng (75 sản phẩm, 20 danh mục, WebP tối giản, 6 banner mỗi shop, gallery tùy chọn, `compareAtPrice`, `colorLabel` và khóa màu nội bộ) trong thư mục tạm, dùng SQLite cô lập; không gọi mạng, không đụng database hay shop hiện có. Phạm vi kiểm: dry-run không ghi, provisioning domain/access, nhập mẫu và quan hệ màu/size theo khóa nội bộ/nhãn sạch/hex, `compare_at_price`, ảnh theo SKU, gallery nhập một lần mỗi sản phẩm, banner URL đúng thứ tự và đúng tenant context, chạy lại idempotent/giữ sửa tay, R2 tenant-scoped dedup + preupload có giới hạn đồng thời/không ACL/lỗi dừng an toàn, từ chối catalog lỗi trước khi ghi và từ chối môi trường/thư mục không an toàn. Một test gọi `App\Services\Fashion\FashionPages` thật qua container (không stub) để xác nhận trang Puck được xuất bản; các test R2 dùng fake uploader/S3 client và `Storage::fake('r2')`. Kiểm tra catalog một shop NHỊP Daily cần xác nhận thêm: chỉ tenant `nhip-daily` được provision, không có thay đổi NẾP, template `storefront.json` được resolve media theo tenant và catalog thiếu/trùng/khóa banner sai bị từ chối trước khi ghi.

Kiểm tra nhanh dữ liệu thật không ghi tệp:

```sh
node tools/uniqlo/enrich.mjs --dry-run
node tools/uniqlo/media-curate.mjs --dry-run
```
