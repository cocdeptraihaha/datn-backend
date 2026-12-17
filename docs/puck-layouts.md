# Puck layouts — API handoff (backend)

Tài liệu bàn giao hợp đồng backend cho bố cục sản phẩm/bộ sưu tập, khối chức năng và lịch sử phiên bản trong `puck-work/backend`. Phạm vi chỉ trong worktree `puck-work/backend`; không thay đổi backend/frontend chính.

## 1. Hợp đồng site-pages dùng chung

Các endpoint hiện hữu giữ nguyên: `GET /api/admin/site-pages`, `GET /api/admin/site-pages/{slug}`, `PUT /api/admin/site-pages/{slug}/draft`, `POST /api/admin/site-pages/{slug}/publish`. Quyền admin vẫn là `auth:sanctum` + host admin + `tenant.permission:site_pages.manage`; public endpoint chạy trên tenant host.

| Method | Path | Body | Trả về |
|---|---|---|---|
| `POST` | `/api/admin/site-pages` | `{slug, title, page_type}` | `201`, `data` là chi tiết trang (như `GET /{slug}`), `draft_version = 1`, `published_* = null`, `draft_data = {content: [], root: {props: {}}}` |
| `GET` | `/api/admin/site-pages/{slug}/versions` | — | `{data: [{version, published_at}, ...]}` sắp xếp mới nhất trước |
| `POST` | `/api/admin/site-pages/{slug}/versions/{version}/restore` | `{expected_version}` | `200`, `data` là chi tiết trang với bản nháp đã thay bằng snapshot; không đổi `published_*` |
| `GET` | `/api/product-layout/{identifier}` | — | Tenant host, public: `{data: PublicSitePage \| null}` |

`PublicSitePage` giữ shape hiện hữu: `{slug, title, published_data}` với media đã hydrate server-side.

### Tạo trang trống

- `page_type` cho phép khi tạo: `content`, `policy`, `product`, `collection`. Không tạo `home` qua endpoint này.
- Trùng `slug` trong tenant trả `422` ở `errors.slug`.
- `slug` tối đa 120 ký tự; `title` bắt buộc, tối đa 180 ký tự.
- Quy tắc theo loại trang:
  - `product`: chỉ `product-layout`, `product-layout-category-{id}`, `product-layout-product-{id}`; `{id}` là số nguyên dương.
  - `collection`: chỉ `collection-layout`.
  - `content` / `policy`: chữ thường, số và gạch nối (`^[a-z0-9]+(?:-[a-z0-9]+)*$`); không được dùng slug dành riêng cho layout (tiền tố `product-layout` hoặc `collection-layout`).

Slug dành riêng và `page_type` tương ứng:

| Slug | `page_type` | Ý nghĩa |
|---|---|---|
| `product-layout` | `product` | Bố cục chung cho trang sản phẩm của shop |
| `product-layout-category-{id}` | `product` | Bố cục theo danh mục `{id}` |
| `product-layout-product-{id}` | `product` | Bố cục riêng cho sản phẩm `{id}` |
| `collection-layout` | `collection` | Bố cục trang bộ sưu tập |

Lưu nháp và xuất bản tiếp tục dùng `expected_version`; xung đột trả `409` phẳng `{message, current_version}` như cũ.

### Lịch sử phiên bản và khôi phục

- Migration tenant bổ sung: `database/migrations/tenant/2026_12_17_000001_create_site_page_versions_table.php`, bảng `site_page_versions` (`site_page_id`, `version`, `title`, `data`, `published_at`, unique `site_page_id + version`). Dữ liệu đã xuất bản trước migration được backfill; trang được seed/tạo trực tiếp sau migration được tạo snapshot hiện hành khi đọc lịch sử/khôi phục (idempotent).
- Mỗi lần `publish` lưu snapshot theo `published_version` (dữ liệu đã sanitize/validate như bản công khai).
- `restore` kiểm tra `expected_version` (lệch trả `409` với `current_version`), `version` không tồn tại trả `404`, rồi sao chép `data`/`title` của snapshot vào bản nháp, tăng `draft_version` và **không** đổi bản đã xuất bản. Muốn công khai phải gọi `publish` tiếp.

### Resolve product layout công khai

`GET /api/product-layout/{identifier}` dùng đúng tiền tố `/api` như `GET /api/products/{identifier}` trên tenant host. `identifier` là id số hoặc slug sản phẩm đang hoạt động (`is_active = true`).

Thứ tự ưu tiên (chỉ xét trang `page_type = product` có bản đã xuất bản):

1. `product-layout-product-{productId}`
2. `product-layout-category-{categoryId}` (danh mục trực tiếp của sản phẩm)
3. `product-layout`
4. `null` — storefront dùng fallback cứng hiện hữu.

Bản nháp không bao giờ lộ. Trang có `published_data.content` rỗng được coi là chưa có bố cục và fallback xuống mức kế tiếp. Sản phẩm không tồn tại/không hoạt động trả `{data: null}` với HTTP `200`.

## 2. Khối mới (allowlist chính xác)

Tên khối hợp lệ:

`ProductGallery`, `ProductHeading`, `ProductPrice`, `ProductVariants`, `ProductPurchase`, `ProductDescription`, `ProductSpecs`, `ProductReviews`, `ProductRelated`, `CollectionListing`, `StorySection`, `TeamSection`, `ContactSection`, `PolicySection`, `TimelineSection`, `StatsSection`, `TestimonialsSection`, `FaqCategories`.

Các khối này dùng được trong `content`, `zones` và trong slot `column1..column4` của `GridSection` (GridSection vẫn không được lồng GridSection).

Quy ước kiểm tra chung:

- Field tuỳ chọn: bỏ qua khi vắng hoặc `null`; nếu có phải đúng kiểu. Field lạ không bị từ chối nhưng vẫn chịu giới hạn payload/depth/tổng block.
- Mọi khoá kết thúc bằng `href` phải là chuỗi (hoặc `null`) và chỉ dùng đường dẫn nội bộ `/...` hoặc `http://`/`https://`.
- `image` / `photo` / `avatar` (và `iconImage` hiện hữu) là object media `{mediaId, alt?}` hoặc `null`; client `url`/`src`/`media` bị loại bỏ khi lưu, URL được hydrate từ bảng `media` của tenant. `mediaId` phải là số nguyên dương và tồn tại trong tenant hiện tại; `alt` tối đa 255 ký tự.
- Giới hạn chung hiện hữu: `MAX_BLOCKS = 100` trên toàn cây, `MAX_PAYLOAD_BYTES = 1 MiB`, `MAX_DEPTH = 12`. Lỗi trả `422` ở `errors.data` dạng `"TênBlock: đường_dẫn_field ..."`.

| Block | Field props được kiểm kiểu (khớp `puck-work/frontend`) |
|---|---|
| `ProductGallery` | `layout` ∈ `main\|grid\|featured`; `ratio` ∈ `square\|portrait\|landscape`; `showThumbnails` bool |
| `ProductHeading` | `title` ≤180; `showBrand`, `showCategory` bool; `align` ∈ `left\|center` |
| `ProductPrice` | `showCompareAtPrice`, `showStock` bool |
| `ProductVariants` | `label` ≤120; `showSku` bool |
| `ProductPurchase` | `showQuantity`, `showBuyNow`, `showAssurance` bool; `addLabel`, `buyLabel` ≤80 |
| `ProductDescription` | `title` ≤180; `emptyText` ≤500 |
| `ProductSpecs` | `title` ≤180; `mode` ∈ `grouped\|tabs\|accordion\|highlights`; `rows` mảng ≤200 object `{key≤120, label≤180, group≤120, hidden bool}` |
| `ProductReviews` | `title` ≤180 |
| `ProductRelated` | `title` ≤180; `source` ∈ `category\|latest`; `limit` int 1..12 |
| `CollectionListing` | `title` ≤180; `sort` ∈ `latest\|price_asc\|price_desc`; `showSidebar`, `showSort` bool; `perPage` int 1..24 |
| `StorySection` | `eyebrow` ≤120; `title` ≤180; `description` ≤5000; `quote` ≤2000; `signature` ≤120; `buttonLabel` ≤80; `buttonHref` ≤500; `imagePosition` ∈ `left\|right`; `headingStyle` ∈ `sans\|serif`; `image` media |
| `TeamSection` | `eyebrow` ≤120; `title` ≤180; `description` ≤5000; `columns` ∈ `"2"\|"3"\|"4"`; `headingStyle` ∈ `sans\|serif`; `members` ≤40 object `{name≤120, role≤120, bio≤2000, href≤500, photo media}` |
| `ContactSection` | `eyebrow` ≤120; `title` ≤180; `description` ≤5000; `hours` ≤500; `note` ≤1000; `buttonLabel` ≤80; `buttonHref` ≤500; `headingStyle` ∈ `sans\|serif`; `channels` ≤20 object `{icon≤60, label≤120, value≤500, href≤500, note≤500}` |
| `PolicySection` | `eyebrow` ≤120; `title` ≤180; `intro` ≤2000; `updatedLabel` ≤180; `showToc` bool; `contactNote` ≤1000; `contactLabel` ≤80; `contactHref` ≤500; `headingStyle` ∈ `sans\|serif`; `sections` ≤50 object `{heading≤180, body≤20000}` |
| `TimelineSection` | `eyebrow` ≤120; `title` ≤180; `description` ≤5000; `layout` ∈ `vertical\|alternating`; `headingStyle` ∈ `sans\|serif`; `items` ≤50 object `{period≤120, title≤180, description≤2000, image media}` |
| `StatsSection` | `eyebrow` ≤120; `title` ≤180; `description` ≤5000; `variant` ∈ `cards\|inline\|tinted`; `columns` ∈ `"2"\|"3"\|"4"`; `headingStyle` ∈ `sans\|serif`; `items` ≤24 object `{icon≤60, value≤120, label≤180, note≤500}` |
| `TestimonialsSection` | `eyebrow` ≤120; `title` ≤180; `description` ≤5000; `layout` ∈ `grid\|featured`; `columns` ∈ `"1"\|"2"\|"3"`; `headingStyle` ∈ `sans\|serif`; `items` ≤30 object `{quote≤2000, author≤120, role≤120, avatar media}` |
| `FaqCategories` | `title` ≤180; `description` ≤2000; `openFirst` bool; `headingStyle` ∈ `sans\|serif`; `categories` ≤30 object `{name≤180, items: mảng ≤50 object {question≤500, answer≤10000}}` |

Các field mới là hợp đồng bổ sung: payload 6 khối cũ và zones cũ không đổi shape, không cần migration dữ liệu.

### Hình dạng JSON ở biên phản hồi

Response admin (create/show/draft/restore) và public (site-pages/product-layout) chuẩn hóa các container rỗng về JSON object đúng schema Puck: `root.props = {}`, block `props = {}` (kể cả block trong `zones` và slot `GridSection`), `zones = {}`. Các danh sách như `content`, giá trị từng zone và `GridSection.column1..4` vẫn là JSON array. Dữ liệu lưu DB không đổi.

## 3. Kiểm thử

Chạy trong `puck-work/backend` trên SQLite `:memory:` (`phpunit.xml`), không cần `.env` thật:

```powershell
composer install
php artisan test
vendor/bin/pint --test
```

Bộ test mới: `tests/Feature/PuckLayoutsTest.php` (tạo trang/layout, slug và quyền, 18 khối mới trong content và GridSection, kiểm kiểu/mode/link/media, phiên bản và restore, thứ tự resolve product > category > shop > fallback và bỏ qua draft/empty).
