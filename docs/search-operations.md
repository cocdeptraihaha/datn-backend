# Vận hành Hybrid Search (EmbeddingGemma + pgvector)

Tài liệu này mô tả kiểm tra trước triển khai, thứ tự rollout, cấu hình worker và rollback cho kế hoạch [PLAN_HYBRID_SEARCH_EMBEDDINGGEMMA.md](../../docs/requirements/PLAN_HYBRID_SEARCH_EMBEDDINGGEMMA.md). Chưa có thao tác nào trong tài liệu được tự động chạy lên production.

## 1. Kiểm tra trước triển khai (read-only)

Chạy **Actions → Deploy backend → Run workflow**, chọn `mode = check` từ nhánh cần kiểm tra. Job `Check VPS readiness` chỉ đọc và không chạy migration, không ghi DB, không sửa `.env`, không đổi service. Log chỉ in các cờ an toàn, không in host, user, URL, token, tên tenant, dữ liệu khách hay vector.

Các cờ mới trong job `check`:

- `laravel_runtime`, `queue_connection`, `cache_store`, `semantic_config`, `semantic_search_enabled`, `semantic_indexing_enabled`: Laravel boot được không, kết nối queue/cache hiệu lực và trạng thái feature flag.
- `vector_installed_version`, `vector_available_version`, `vector_namespace`: phiên bản pgvector đang bật trong database ứng dụng, phiên bản package có sẵn trên PostgreSQL và schema chứa extension (mong đợi `public`).
- `db_role_superuser`, `db_role_connect`, `db_role_create`, `db_role_public_usage`, `db_role_public_create`, `db_role_vector_usage`, `db_vector_cast`: quyền của role ứng dụng, quyền trên `public`, quyền dùng type `public.vector` và thử cast `NULL::public.vector` (không đọc/ghi bảng).
- `tenant_public_usage`, `tenant_vector_usage`, `tenant_vector_cast`: kiểm tra trên connection `tenant` rằng connection của tenant cũng dùng được `public.vector`.
- `embedding_health_status/model/dimensions`: gọi `GET /health` với giá trị mặc định của service local, chỉ báo status/model/dimensions.
- `embedding_product_status/model/dimensions`, `embedding_query_status/model/dimensions`: một lần gọi tổng hợp `POST /embed/product` và `POST /embed/query` với dữ liệu tổng hợp, kiểm tra HTTP thành công, đúng model, đúng dimensions và vector hữu hạn; không in URL, token, nội dung response hay vector.
- `queue_service`, `embedding_queue_service`, `queue_worker_processes`: trạng thái `datn-queue`, `datn-queue-embeddings` và số tiến trình `artisan queue:work`.

Nếu cần kiểm tay trên server, dùng các truy vấn chỉ đọc sau bằng role đọc phù hợp (không dùng tài khoản ứng dụng để tự tạo extension):

```sql
SELECT e.extversion, n.nspname
FROM pg_extension e
JOIN pg_namespace n ON n.oid = e.extnamespace
WHERE e.extname = 'vector';

SELECT default_version
FROM pg_available_extensions
WHERE name = 'vector';

SELECT current_database(),
       has_schema_privilege(current_user, 'public', 'USAGE'),
       has_type_privilege(current_user, 'public.vector', 'USAGE'),
       (NULL::public.vector) IS NULL;
```

Nếu extension `vector` chưa có trong database ứng dụng, DBA/Ops cài đặt và bật ở cấp database theo quy trình riêng; ứng dụng không tự tạo extension khi thiếu quyền.

## 2. Cấu hình và feature flag

Các khóa trong `config/semantic-search.php` (biến môi trường tương ứng):

| Khóa | Biến môi trường | Ghi chú |
|---|---|---|
| `enabled` | `SEMANTIC_SEARCH_ENABLED` | Mặc định tắt; tắt là fallback tìm kiếm từ khóa, không xóa bảng hay migration |
| `indexing_enabled` | `SEMANTIC_INDEXING_ENABLED` | Cho phép backfill/tạo embedding trước khi bật phục vụ; nếu không đặt thì kế thừa `enabled` |
| `url` | `EMBEDDING_API_URL` | API nội bộ local, không mở ra Internet và không in ra log |
| `model` | `EMBEDDING_MODEL` | Kiểm tra model trả về khớp cấu hình |
| `dimensions` | `EMBEDDING_DIMENSIONS` | `768` với EmbeddingGemma Q4 |
| `connect_timeout` / `query_timeout` / `product_timeout` | `EMBEDDING_CONNECT_TIMEOUT` / `EMBEDDING_QUERY_TIMEOUT` / `EMBEDDING_PRODUCT_TIMEOUT` | Timeout riêng cho kết nối, truy vấn và tạo vector sản phẩm |
| `query_cache_ttl` / `cache_ttl` | `EMBEDDING_QUERY_CACHE_TTL` / `SEMANTIC_SEARCH_CACHE_TTL` | Cache embedding truy vấn theo tenant và cache kết quả tìm kiếm |
| `candidates` / `min_length` | `SEMANTIC_SEARCH_CANDIDATES` / `SEMANTIC_SEARCH_MIN_LENGTH` | Số ứng viên vector và độ dài tối thiểu trước khi gọi AI |
| `vi_filter_enabled` / `vi_min_similarity` | `SEMANTIC_VI_FILTER_ENABLED` / `SEMANTIC_VI_MIN_SIMILARITY` | Mặc định true / 0,61; lọc từng ứng viên semantic cho truy vấn tiếng Việt đủ chắc chắn, hiệu chỉnh với EmbeddingGemma Q4 |

Với truy vấn mua sắm được bộ nhận diện cục bộ xác định chắc chắn là tiếng Việt, các semantic candidate có cosine similarity dưới 0,61 bị loại **trước RRF**. Nhánh keyword (bao gồm exact SKU/name) không bị loại vì cosine thấp. Truy vấn tiếng Anh, hỗn hợp, mơ hồ hoặc có từ ngoài từ vựng nhận diện giữ hành vi hybrid cũ; không gọi model để nhận diện ngôn ngữ. Đây không phải bộ nhận diện ngôn ngữ tổng quát. Nếu đổi embedding model, bộ lọc tự ngừng vì chưa hiệu chỉnh thang điểm model mới. Có thể tắt bằng `SEMANTIC_VI_FILTER_ENABLED=false`; khóa cache chứa phiên bản chính sách và ngưỡng hiệu lực để không tái sử dụng kết quả cũ. Không thay đổi truy vấn vector của related products hoặc cách lưu embedding.

`EmbeddingService` chịu trách nhiệm cache truy vấn theo tenant, khóa chống trùng và cầu dao (breaker) khi service lỗi; caller chịu trách nhiệm kiểm tra feature flag. Khi AI lỗi/timeout/503, service trả `null` và tìm kiếm tiếp tục bằng từ khóa; không ghi vector vào log. Không gọi health check trước mỗi truy vấn.

Hợp đồng triển khai cần giữ nguyên:

- Bảng tenant `product_embeddings` gồm `id`, `product_id` (unique, FK cascade), `embedding` (`vector(768)` ở `public.vector` trên PostgreSQL, text trên SQLite), `content_hash`, `model_version`, `embedded_at`, `created_at`, `updated_at`.
- Truy vấn PostgreSQL dùng `CAST(? AS public.vector)` và `OPERATOR(public.<=>)` để không phụ thuộc `search_path` của tenant.
- `GET /api/products` giữ envelope cũ; hỗ trợ `search`, `category_id`, `sort=relevance|price_asc|price_desc`, `page`, `per_page`; không truyền `search` giữ hành vi cũ.

## 3. Thứ tự rollout

1. Chạy preflight `mode = check`, xác nhận pgvector trong database ứng dụng, namespace `public`, quyền tenant `public.vector`, embedding health và hai synthetic POST đều `ok`; xác nhận `queue_service` active.
2. Deploy backend với `SEMANTIC_SEARCH_ENABLED=false` và `SEMANTIC_INDEXING_ENABLED=false`; sau đó `php artisan optimize` nếu đã có config cache.
3. Chạy tenant migration đã được duyệt trên một cửa sổ thấp tải:
   ```bash
   php artisan tenants:migrate --force
   ```
4. Cài worker embedding riêng ở mục 4 bên dưới; giữ duy nhất một tiến trình worker cho queue `embeddings`.
5. Bật `SEMANTIC_INDEXING_ENABLED=true` (giữ `SEMANTIC_SEARCH_ENABLED=false` để chưa phục vụ semantic cho khách), làm mới config (`php artisan optimize`), rồi đồng bộ thử một tenant bằng command reindex:
   ```bash
   php artisan search:reindex --tenant=<tenant-id> --dry-run
   php artisan search:reindex --tenant=<tenant-id>
   ```
6. Kiểm tra kết quả thực tế trên shop thử: số sản phẩm có vector, tìm kiếm có dấu/không dấu/SKU, fallback khi tắt AI, cách ly hai shop. Ghi lại benchmark trước/sau.
7. Backfill các tenant còn lại theo từng đợt, theo dõi dung lượng queue, RAM/CPU container và tỷ lệ fallback.
8. Khi backfill ổn định, bật `SEMANTIC_SEARCH_ENABLED=true`, chạy:
   ```bash
   php artisan optimize
   php artisan queue:restart
   ```
   và reload PHP-FPM theo quy trình deploy hiện hành (hoặc chạy deploy chuẩn để áp dụng cấu hình).
9. Deploy frontend, kiểm tra tìm kiếm, gợi ý, phân trang, lọc/sắp xếp và giao diện mobile/desktop.
10. Không tự chạy `search:reindex --all --force` trên production khi chưa được duyệt.

## 4. Queue worker đơn (khuyến nghị)

`QUEUE_CONNECTION=database` theo `.env` production hiện hành; queue `embeddings` tách khỏi `datn-queue` để không chiếm worker email/đơn hàng/thanh toán. Khuyến nghị **một** worker cho `embeddings` (concurrency model inference = 1):

`/etc/systemd/system/datn-queue-embeddings.service`:

```ini
[Unit]
Description=DATN single embedding queue worker
After=network.target postgresql.service

[Service]
User=www-data
Group=www-data
WorkingDirectory=/var/www/datn/backend
Restart=always
RestartSec=5
ExecStart=/usr/bin/php artisan queue:work --queue=embeddings --sleep=3 --tries=3 --backoff=30 --max-time=3600 --memory=256

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now datn-queue-embeddings
```

- Không scale service này lên nhiều bản sao khi chưa benchmark; giữ đúng một tiến trình `queue:work` cho `embeddings`.
- Giữ nguyên `datn-queue` hiện có cho các job khác.
- Sau mỗi deploy đã chạy `php artisan queue:restart` để worker nhận code mới; kiểm tra `systemctl is-active datn-queue-embeddings`.
- Job embedding phải tự khởi tạo và giải phóng tenant context, kiểm tra lại sản phẩm/hash trước khi ghi và không làm hỏng thao tác CRUD khi AI lỗi.

## 5. Kiểm thử PostgreSQL cô lập trên CI

Workflow mới `.github/workflows/search-postgres.yml`:

- Chạy khi push nhánh `qa/search-postgres` hoặc `workflow_dispatch`; không dùng repository secrets.
- Dùng service `pgvector/pgvector:pg16`, database tạm `datn_search_test` với thông tin đăng nhập test-only; PHP 8.3 có `pdo_pgsql`.
- Tạo extension `vector` chỉ trong database tạm, chạy `php artisan test tests/Feature/Search/PostgresVectorTest.php`.
- Test `PostgresVectorTest` tự bỏ qua nếu không đặt `SEARCH_PG_TEST=1`; nếu chạy thì từ chối host ngoài loopback và database không có tiền tố `datn_search_test`, dùng kết nối riêng, chạy migration Laravel thật trên hai tenant schema tạm (`searcha`, `searchb`), kiểm tra schema `product_embeddings`, unique/cascade, cosine ranking bằng `OPERATOR(public.<=>)` và cách ly giữa hai schema, sau đó xóa hai schema tạm.
- Bước cuối `always()` chỉ drop database `datn_search_test` sau khi kiểm tra tiền tố; service container CI bị hủy cùng job. Không chạm database cấu hình khác.

Chạy cục bộ an toàn chỉ với một database PostgreSQL cô lập đã tạo sẵn và extension `vector`:

```bash
SEARCH_PG_TEST=1 \
SEARCH_PG_HOST=127.0.0.1 SEARCH_PG_PORT=5432 \
SEARCH_PG_DATABASE=datn_search_test \
SEARCH_PG_USERNAME=postgres SEARCH_PG_PASSWORD=<test-password> \
APP_ENV=testing CACHE_STORE=array QUEUE_CONNECTION=sync DB_CONNECTION=sqlite DB_DATABASE=:memory: \
php artisan test tests/Feature/Search/PostgresVectorTest.php
```

Không truyền host/DB production hoặc credential thật vào biến `SEARCH_PG_*`.

## 6. Rollback nhanh

Tắt feature flag trên `.env` của VPS:

```dotenv
SEMANTIC_SEARCH_ENABLED=false
SEMANTIC_INDEXING_ENABLED=false
```

Sau đó làm mới config và worker theo quy trình hiện hành:

```bash
php artisan optimize
php artisan queue:restart
```

và reload PHP-FPM qua deploy/reload hiện có. Không cần xóa bảng `product_embeddings`, không rollback migration, không đổi API contract; tìm kiếm trở lại keyword search (vẫn giữ cải tiến keyword không dấu/SKU) và `GET /api/products` không có `search` giữ nguyên. Nếu cần dừng backfill, tắt `SEMANTIC_INDEXING_ENABLED` trước và để worker `embeddings` xử lý nốt hoặc dừng service `datn-queue-embeddings` sau khi xác nhận không còn job cần thiết. Mọi thao tác dữ liệu/DB production khác phải có kế hoạch và phê duyệt riêng.
