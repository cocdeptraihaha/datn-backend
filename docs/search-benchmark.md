# Benchmark chất lượng và kiểm thử tải tìm kiếm Hybrid

Tài liệu này mô tả bộ công cụ QA cô lập cho Phase 10 của
`docs/requirements/PLAN_HYBRID_SEARCH_EMBEDDINGGEMMA.md`. Phạm vi công cụ và CI
gồm `backend/scripts/search/**`, `backend/.github/workflows/search-benchmark.yml`
và tài liệu này; không sửa ứng dụng, không dùng tenant thật, không gọi
production, không ghi dữ liệu thật và không mô phỏng điểm chất lượng của model
để báo cáo như kết quả thật.

## 1. Thành phần

| Tệp | Vai trò |
|---|---|
| `scripts/search/fixtures/products.json` | 37 sản phẩm tổng hợp: 36 active + 1 inactive guard (`is_active=false`) |
| `scripts/search/fixtures/queries.json` | 66 truy vấn đã gắn nhãn trước, chia đúng 9 nhóm |
| `scripts/search/benchmark.php` | Benchmark chất lượng trên SQLite `:memory:` + cache array, gọi service/endpoint backend thật |
| `scripts/search/load_harness.py` | Harness tải đồng thời 1/5/10, chỉ GET, chỉ loopback, tự kiểm tra offline |

Bộ truy vấn có 9 nhóm: `vi_diacritics` (6), `vi_no_diacritics` (6), `en` (6),
`vi_en_mix` (7), `use_case` (9), `exact_name` (8), `sku` (8), `irrelevant` (8),
`typo` (8). Nhãn gồm `expected_ids` chính xác theo ID fixture, `semantic_use=true`
cho các truy vấn công dụng/ngữ nghĩa, và `rank_guard` cho `iphone 15` (ID 8 phải
xếp trên iPhone 14 ID 9). `expected_ids=[]` là nhóm không có đáp án, được chấm
riêng bằng tỷ lệ dương tính sai thay vì đưa vào Top-1/Recall@5/MRR.

Các ví dụ trong plan đều có mặt: `Dụng cụ rán trứng`, `Đồ dùng mang nước đi học`,
`Tôi muốn uống sinh tố`, `Quà tặng tân gia`, `Đồ dùng nấu cơm`,
`chao chong dinh`, `wireless headphones`, `tai nghe wireless`, `iphone 15`, tên
sản phẩm chính xác và SKU chính xác.

Sản phẩm 37 (inactive) dùng để kiểm bộ lọc `is_active`; mọi kết quả trả về phải
có `inactive_leaks=0`.

## 2. Lệnh chạy

Chạy từ thư mục `DATN/` hoặc `backend/` (script tự xác định đường dẫn).

### 2.1 Tự kiểm tra offline (không gọi AI, không cần server)

```powershell
php backend/scripts/search/benchmark.php --self-check
python backend/scripts/search/load_harness.py --self-check
```

- `benchmark.php --self-check` xác minh fixture/nhãn, phép tính metrics, guard
  URL/loopback, bootstrap SQLite `:memory:` + cache array, seed 37 sản phẩm, chạy
  service keyword thật, kiểm inactive filter, và kiểm wiring live bằng
  `Http::fake` (health + 37 embeddings + 768 chiều + `embedQuery` + nhánh semantic
  của `ProductSearchService`). Wiring tự kiểm tra chỉ xác nhận nối dây, không
  tạo hoặc báo cáo điểm chất lượng giả.
- `load_harness.py --self-check` xác minh fixture, phép tính percentile/metrics,
  guard loopback/GET/allowlist, parser/công thức `X-Test-Search-Cache` và
  `X-Test-Search-Mode` (chỉ search, rates + sample counts, bỏ qua endpoint khác),
  lập kế hoạch request và chạy thử đồng thời trên stub loopback tổng hợp có phát
  header test. Số đo trong self-check là dữ liệu stub, không phải kết quả của
  ứng dụng hay model.

### 2.2 Benchmark chất lượng với AI thật (tuần tự, sau khi có loopback API)

#### Chạy trên GitHub Actions (manual, main-only)

Workflow `.github/workflows/search-benchmark.yml` chạy benchmark trên
`ubuntu-latest` của GitHub runner, không chạy trên VPS (run `50281320376` thất
bại vì VPS thiếu `pdo_sqlite`). Kích hoạt bằng `workflow_dispatch` trên `main`;
giữ nguyên `concurrency` nhóm `search-benchmark` và `cancel-in-progress: false`.

- Runner checkout `main`, cài PHP 8.3 kèm `pdo_sqlite`/`sqlite3`, cài Composer
  dependencies và tạo APP_KEY test mới bằng
  `php artisan key:generate --env=testing --force`. Benchmark vẫn ép cô lập
  SQLite `:memory:`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, mail/session
  array và log tắt; không kết nối DB cấu hình hay VPS.
- Một step SSH riêng (chỉ step này nhận các secret hiện có `VPS_HOST`,
  `VPS_USER`, `VPS_PORT`, `VPS_PASSWORD`, `VPS_SSH_KEY`,
  `VPS_SSH_PASSPHRASE`) tạo key tạm mode 0600, askpass tạm (hỗ trợ cả password
  và passphrase), known_hosts tạm với `StrictHostKeyChecking accept-new` và
  `GlobalKnownHostsFile /dev/null`. SSH chỉ mở local forwarding
  `-N -T -L 127.0.0.1:8100:127.0.0.1:8100`; không gửi lệnh remote, không thay
  đổi tunnel hiện có, không đưa secret lên command line/log.
- Step benchmark trên runner (không có secret env) chạy tuần tự
  `scripts/search/benchmark.php --embed-url=http://127.0.0.1:8100` qua tunnel
  loopback, giữ nguyên kiểm tra health/model/768 chiều, product sync tuần tự và
  aggregate validation; raw JSON chỉ nằm trong biến tạm và stderr bị chặn, chỉ in
  bản tổng hợp đã lọc, không ghi raw data/log.
- Step cleanup `always()` và trap khi khởi tạo lỗi dừng đúng PID SSH tunnel do
  step tạo và xoá `${RUNNER_TEMP}/search-benchmark-ssh`; không chạy lệnh, deploy
  hay ghi dữ liệu trên VPS.

#### Chạy local (tuần tự, sau khi có loopback API)

Chỉ dùng một cổng loopback trên máy đang phát triển/phát lại API EmbeddingGemma
cục bộ; không trỏ vào production hoặc dùng thông tin xác thực thật. Script tự
ép môi trường cô lập trước khi boot Laravel:

```powershell
php backend/scripts/search/benchmark.php `
  --embed-url=http://127.0.0.1:<loopback-port> `
  --model=embeddinggemma-300m-q4 `
  --json-out=benchmark-result.json
```

Tùy chọn thêm `--details` để xuất ranking/failure theo từng truy vấn. Có thể đổi
fixture bằng `--queries=...` và `--products=...`; model mặc định là
`embeddinggemma-300m-q4`, dimensions cố định 768 theo hợp đồng.

Script live thực hiện tuần tự, mỗi lần một inference:

1. Gọi `EmbeddingService::health()` qua `GET /health`; yêu cầu `available=true`,
   đúng model, đúng 768 chiều.
2. Seed fixture, rồi với từng sản phẩm gọi thật
   `ProductEmbeddingService::sync($id, true)` → `ProductEmbeddingService` +
   `ProductSearchDocumentBuilder` + `EmbeddingService::embedProduct` →
   `POST /embed/product`, ghi `product_embeddings` SQLite và kiểm mọi vector lưu
   DB có đúng 768 số hữu hạn, `content_hash` SHA-256 và `model_version`.
3. So sánh 4 phương pháp trên cùng fixture:
   - `legacy_keyword_like`: tái hiện đúng truy vấn `LIKE` tên/thương hiệu hiện
     tại của `TenantProductController` trước tích hợp (SQL thật trên fixture,
     `latest()`).
   - `keyword_flag_off`: gọi thật `ProductSearchService::search(..., false)`.
   - `semantic`: gọi thật `SearchQueryNormalizer` +
     `EmbeddingService::embedQuery` (`POST /embed/query`) +
     `SemanticProductSearch::search`, không trộn keyword.
   - `hybrid`: gọi thật `ProductSearchService::search(..., true)` gồm
     `KeywordProductSearch` + `SemanticProductSearch` + `HybridRankingService`.
4. Trước mỗi phương pháp query, cache array được flush để đo độc lập; các truy vấn
   chạy tuần tự. Nếu health/sync/vector sai, script dừng ngay; nếu một truy vấn
   live thất bại, truy vấn đó được đếm vào `failed_queries` và ranking rỗng, không
   bị che bằng kết quả giả.

Output có `mode: "live_sequential_ai"`, `isolation`, `embedding`, `methods` và
`latency_note`. Kết quả chỉ là đo trên catalog tổng hợp, SQLite trong bộ nhớ;
không phải số đo PostgreSQL/pgvector thật hay production.

### 2.3 Load harness đồng thời 1/5/10 (chỉ GET, không ghi dữ liệu)

Chuẩn bị một server Laravel cô lập trên loopback (ví dụ fixture SQLite riêng đã
seed catalog/test cart; không dùng tenant thật), rồi chạy:

```powershell
python backend/scripts/search/load_harness.py `
  --base-url http://127.0.0.1:<loopback-port> `
  --tenant-host <fixture-shop>.localhost `
  --cart-session <existing-fixture-cart-session> `
  --levels 1,5,10 `
  --requests-per-user 20 `
  --scenario mixed `
  --server-pid <server-pid> `
  --queue-db <isolated-sqlite-db-path> `
  --json-out=load-result.json
```

- Chỉ chấp nhận host loopback (`localhost`, `127.0.0.0/8`, `::1`), từ chối URL
  credential/non-loopback; chỉ dùng `GET` và allowlist đường dẫn/query.
- Endpoint được gọi:
  - Search: `GET /api/products?search=<query>&sort=relevance&per_page=12`
  - API sản phẩm: `GET /api/products?per_page=12`
  - Giỏ hàng: `GET /api/cart` với `X-Cart-Session` có sẵn của fixture. Nếu không
    truyền `--cart-session`, probe cart được bỏ qua (không gọi để tránh
    `firstOrCreate` tạo cart).
  - Ảnh hưởng checkout: `GET /api/checkout/sepay-bank-hub` (availability chỉ đọc).
    Harness từ chối `POST /api/checkout`, `POST /api/checkout/quote` và mọi method
    khác vì chúng ghi dữ liệu.
- Chỉ đọc header test trên response **search** khi môi trường kiểm thử cô lập
  cung cấp (không sửa controller; worker khác thêm header):
  - `X-Test-Search-Cache`: `hit` hoặc `miss` (không phân biệt hoa thường).
  - `X-Test-Search-Mode`: `semantic`, `fallback` hoặc `keyword`.
  Header thiếu, sai giá trị, hoặc gắn trên API sản phẩm/cart/checkout đều bị bỏ
  qua, không tính vào mẫu và không bị suy đoán.
- `--scenario mixed` trộn search/API/cart/checkout theo trọng số
  `5/2/1/2`; `--scenario search` chỉ gọi search.
- Mỗi mức đồng thời chạy `levels` × `requests_per_user` request; nhóm người dùng
  ảo giữ kết nối HTTP theo phiên, query chọn vòng từ fixture.
- Có thể bỏ `--server-pid`/`--queue-db`/`--scenario` (mặc định mixed) tùy môi
  trường; nếu thiếu thì trường tương ứng là `null`/`available=false`, không bịa.

## 3. Metrics và cách đọc kết quả

Với mỗi phương pháp trong `benchmark.php`:

- `top1`: tỷ lệ truy vấn có kết quả đứng đầu thuộc `expected_ids` (trên các
  truy vấn có expected).
- `recall_at_5`: tỷ lệ sản phẩm đúng trong `expected_ids` xuất hiện trong top 5,
  trung bình theo truy vấn.
- `mrr`: trung bình nghịch đảo hạng của sản phẩm đúng đầu tiên.
- `no_answer_false_positive_rate`: tỷ lệ truy vấn `irrelevant` trả về ít nhất một
  sản phẩm (càng thấp càng tốt; loại khỏi 3 chỉ số trên).
- `rank_guard_passed/checked`: kiểm tiêu chí `iphone 15` xếp trên iPhone 14 khi cả
  hai cùng trả về.
- `inactive_leaks`: số sản phẩm inactive lọt vào ranking; phải bằng 0.
- `latency_ms`: `avg_ms`, `p95_ms`, `max_ms` theo thời gian từng truy vấn
  (percentile nearest-rank, làm tròn 3 chữ số).
- `failed_queries`: số truy vấn live không lấy được embedding/vector hợp lệ.

Load harness trả:

- Per mức: `total_requests`, `duration_s`, `throughput_rps`, `success/errors`,
  `status_counts`, `latency` (`avg_ms`, `p50_ms`, `p95_ms`, `p99_ms`, `max_ms`,
  `min_ms`), `per_endpoint` với cùng metrics + `success_rate`, `server_process`
  (`cpu_avg_pct`, `rss_mb_start`, `rss_mb_end`, `rss_mb_max_observed`),
  `queue_backlog` (`before`, `after`, `delta`), và `observability`.
- `observability` chỉ tổng hợp từ response **search**:
  - Cache: `cache_hit_rate = hit / (hit + miss)`, `cache_hit_samples`,
    `cache_hit_counts` (`hit`, `miss`), `cache_hit_rate_status`,
    `cache_hit_source`. Ưu tiên `X-Test-Search-Cache`; nếu không có thì dùng
    legacy `X-Cache`/JSON meta và ghi `source = X-Cache/meta`. Không có header thì
    `cache_hit_rate = null`, `cache_hit_samples = 0`, status
    `not_exposed_by_endpoint`.
  - Mode: `search_mode_samples`, `search_mode_counts` (`semantic`, `fallback`,
    `keyword`), `semantic_rate`/`semantic_count`, `ai_fallback_rate`/
    `ai_fallback_samples`/`ai_fallback_count`, `keyword_rate`/`keyword_count`,
    `ai_fallback_rate_status`, `ai_fallback_source`. Với `X-Test-Search-Mode`,
    `search_mode_samples` = tổng response có mode hợp lệ,
    `ai_fallback_samples` = cùng tổng mẫu đó, `ai_fallback_count` = số response
    `fallback`, và `ai_fallback_rate = fallback / search_mode_samples`; các rate
    semantic/keyword cũng chia cho `search_mode_samples`. Nếu không có header mode
    thì fallback về `meta.semantic_used` legacy (chỉ có `ai_fallback_*`).
  - `cache_hit_samples`/`search_mode_samples` là số mẫu header hợp lệ thực tế;
    tự kiểm tra chứng minh chúng chỉ bằng số request search, không gồm product/
    cart/checkout.
- Percentile dùng nearest-rank: `index = ceil(p/100 * n) - 1`.

## 4. Giới hạn và quy tắc an toàn

- **Không có production/live tenant**: mọi sản phẩm/truy vấn là tổng hợp trong
  fixture; không đọc bảng của shop thật, không dùng credential, không sửa `.env`
  và không gọi URL ngoài loopback.
- **CI GitHub Actions**: workflow chỉ chạy trên runner tạm, không thực thi hay ghi
  dữ liệu trên VPS; secret chỉ nằm trong step SSH local-forwarding, được dọn cùng
  key/askpass/known_hosts tạm và tunnel PID trên runner.
- **Không ghi dữ liệu live**: load harness chỉ GET; probe cart yêu cầu session
  cart đã tồn tại trong fixture; checkout chỉ kiểm GET availability, không chạy
  tạo quote/đặt hàng.
- **Điền khuyết minh bạch**: `benchmark.php` không chạy semantic/hybrid khi
  không có `--embed-url`; self-check chỉ là chẩn đoán keyword + wiring với
  `Http::fake`. Không có điểm chất lượng model giả trong báo cáo.
- **Cache hit rate / AI fallback rate**: load harness chỉ đọc header test
  `X-Test-Search-Cache` (`hit`/`miss`) và `X-Test-Search-Mode`
  (`semantic`/`fallback`/`keyword`) trên response search khi môi trường kiểm thử
  cô lập phát chúng; API công khai/production không bị thay đổi bởi harness và
  lần chạy này không sửa controller. Nếu không có header test, harness có thể đọc
  legacy `X-Cache`/JSON meta `semantic_used`/`cache_hit`/`cached`; thiếu hết thì
  trả `null`, sample count 0 và `not_exposed_by_endpoint`. Không bao giờ suy đoán
  từ độ trễ hoặc gán giá trị giả.
- **CPU/RAM**: chỉ lấy mẫu một tiến trình server qua `--server-pid` ở đầu/cuối
  mỗi mức (`/proc` trên Linux hoặc `Get-Process` trên Windows); không phải đỉnh
  RAM thực và không bao phủ nhiều worker/Apache. Có thể truyền PID đơn hoặc dùng
  giám sát hệ thống bên ngoài cho server nhiều tiến trình.
- **Queue backlog**: chỉ đọc được khi truyền `--queue-db` trỏ tới file SQLite cô
  lập và bảng `jobs`; mở chế độ read-only. Queue storage khác cần đo ngoài.
- **Độ trễ**: benchmark đo trong tiến trình trên SQLite `:memory:`; load harness
  đo phía client qua loopback, chưa gồm độ trễ mạng WAN. Không suy diễn p95
  PostgreSQL/pgvector thật từ các số này.
- **Rate limit**: chính sách mới giới hạn tần suất các request tìm kiếm có `search`
  (filled search) theo tenant và IP, không áp dụng cho các lượt xem/duyệt sản
  phẩm không liên quan. Khi vượt ngưỡng, API trả HTTP 429 kèm header
  `Retry-After`; ngưỡng cụ thể chưa được xác nhận nên tài liệu không nêu một con
  số cố định. Ở mức tải 5/10 với `requests-per-user` lớn, kết quả vẫn có thể xuất
  hiện 429 trong `status_counts`/`errors`; harness không retry hay che 429, hãy
  đọc `Retry-After`/giảm tải hoặc dùng server cô lập phù hợp.
- **PostgreSQL cô lập (CI)**: [run 50276265682](https://github.com/cocdeptraihaha/datn-backend/actions/runs/50276265682)
  trên commit `c2705a0` đạt 6 test, 108 assertions cho `PostgresVectorTest` trên
  `pgvector/pgvector:pg16` cô lập. Đây là bằng chứng kiểm thử migration và truy vấn
  vector trên PostgreSQL cô lập, tách biệt với benchmark chất lượng; không phải
  số đo benchmark trên production.
- **Model**: chỉ dùng API EmbeddingGemma hiện có qua cổng loopback do người chạy
  truyền; không tải model, không đổi container, không gọi API trả phí.
- Các số trong `--self-check` (đặc biệt stub HTTP và metrics keyword) là kiểm tra
  hạ tầng/công cụ, không phải kết quả nghiệm thu chất lượng tìm kiếm.
