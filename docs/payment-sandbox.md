# Vận hành payment sandbox (Bank Hub IPN)

Tài liệu này mô tả workflow `.github/workflows/payment-sandbox.yml`, script `.github/workflows` gọi trong `scripts/payment-ops/`, và các bước chuẩn bị IPN cho giao dịch Bank Hub sandbox. Mọi thao tác trên VPS chỉ chạy khi Product Owner/vận hành **chạy tay** workflow từ nhánh `main`. Không có thao tác nào tự chạy khi push, không ghi `.env`, không tạo giao dịch thật hoặc thử IPN hợp lệ, không đổi service khác.

Workflow dùng cùng bộ bảo vệ với `search-operations.yml`:

- `workflow_dispatch` thủ công, chỉ cho phép `github.ref == refs/heads/main` (và kiểm tra lại `ref_name` = `main` khi chạy).
- Cùng repository secrets `VPS_HOST`, `VPS_USER`, `VPS_PASSWORD`/`VPS_SSH_KEY` (và `VPS_PORT`, passphrase, fingerprint), cùng ghim `appleboy/ssh-action` theo commit SHA, cùng `VPS_DEPLOY_PATH` mặc định `/var/www/datn/backend`.
- `concurrency: deploy-backend`, `cancel-in-progress: false`.
- Trên VPS: đúng gốc Git work tree, nhánh `main`, remote khớp `github.repository`, không file tracked bẩn, `HEAD` bằng đúng commit của workflow, script `scripts/payment-ops` được track và không khác HEAD, đường dẫn script là file thường không symlink.

Input `operation` là danh sách đóng, mặc định `status`:

| Operation | Tác dụng |
|---|---|
| `status` (mặc định) | Chỉ đọc. Không thay đổi gì trên VPS. |
| `ipn-setup` | Cài/kiểm tra Nginx loopback riêng chỉ nhận IPN, chạy `nginx -t` có rollback, reload nginx. Không cấu hình Cloudflare. |
| `ipn-remove` | Gỡ đúng cấu hình Nginx do script quản lý, rollback khi `nginx -t` lỗi. |
| `timer-install` | Cài hoặc xác nhận timer cron mỗi phút cho **duy nhất** lệnh hết hạn đã được xác minh. |
| `timer-remove` | Gỡ đúng file cron do script quản lý. |

## 1. Kiểm tra trạng thái (read-only)

Chạy **Actions → Payment sandbox operations → Run workflow**, chọn `operation = status`, nhánh `main`. Log chỉ gồm cờ boolean/token trạng thái, không in giá trị secret, token, tài khoản ngân hàng, mã giao dịch hay nội dung khách. Không có lần gọi giao dịch/giả lập tới SePay; probe IPN nội bộ dùng khóa sai nên bị từ chối trước khi xử lý dữ liệu.

Các cờ `ops.php`:

- `laravel_runtime`: app Laravel bootstrap được không.
- `bank_hub_config_enabled`, `bank_hub_config_simulation`: cờ cấu hình hiệu lực đọc từ `config('services.sepay_bank_hub')`.
- `bank_hub_credentials_present`, `bank_hub_ipn_key_present`: chỉ boolean có/không, không in giá trị.
- `bank_hub_effective_enabled`, `bank_hub_effective_simulation`: kết quả tương đương `BankHubService::enabled()` và `simulationEnabled()` (simulation còn cần cờ bật và cấu hình enabled đầy đủ, base URL sandbox cố định).
- `central_migrations_ready`, `central_bank_hub_connections_table`: đủ file migration trung tâm đã chạy và bảng `bank_hub_connections` tồn tại.
- `qa_tenant_resolved`, `tenant_migrations_ready`, `tenant_bank_hub_payments_table`: tenant QA `nep-nha-qa17` (hoặc domain `nep-nha-qa17.localhost`) giải được, migration tenant đã chạy đủ và bảng `bank_hub_payments` tồn tại.
- `route_ipn_ready`, `route_availability_ready`, `route_simulation_ready`: route `POST api/webhooks/sepay-bank-hub`, `GET api/checkout/sepay-bank-hub`, `POST api/checkout/sepay-bank-hub/simulate` đã đăng ký.

Các cờ `run.sh`:

- `expiry_command_ready`: có đúng lệnh cố định `payments:expire-bank-hub` trong `artisan list --raw`.
- `qa_availability_http_ok`, `qa_availability_available`: gọi HTTP nội bộ `http://127.0.0.1/api/checkout/sepay-bank-hub` với `Host: nep-nha-qa17.localhost`, chỉ báo boolean HTTP 200 và `available` true/false.
- `ipn_local_invalid_auth_401`: `POST http://127.0.0.1/api/webhooks/sepay-bank-hub` với `Host: localhost` và header `Authorization: Apikey invalid-probe`, chỉ báo đúng HTTP `401`. Không gửi dữ liệu giao dịch thật.
- `nginx_binary`, `nginx_tls_config`, `nginx_tls_listener`, `nginx_service_active`: có binary nginx, cấu hình có listener `443` + `ssl`, socket đang nghe `443`, service nginx active.
- `cloudflared_binary`, `cloudflared_service_active`, `cloudflared_process`: có binary, service `cloudflared` active, tiến trình cloudflared đang chạy.
- `schedule_runner_cron`, `schedule_runner_systemd`, `schedule_runner_present`: có `schedule:run`/`schedule:work` qua cron (`/etc/cron.d/datn-scheduler`, `/etc/crontab`, crontab) hoặc hệ thống/systemd active/enabled chạy `artisan schedule:run|work`.
- `ipn_listener_config_managed`, `ipn_listener_enabled`, `ipn_listener_port_open`: cấu hình Nginx IPN đúng mẫu quản lý, symlink enabled đúng, cổng loopback đang nghe.
- `expiry_timer_present`, `expiry_timer_managed`: file cron hết hạn tồn tại và khớp đúng nội dung quản lý.
- `status_ok=yes`: các probe hoàn tất.

Không có cờ nào chứa host thật, user, tài khoản, mã đơn hay secret. Status mặc định không ghi file, không reload service, không đổi cấu hình.

## 2. Listener Nginx loopback chỉ cho IPN

`ipn-setup` tạo **một** server Nginx riêng chỉ nghe loopback cố định `127.0.0.1:18081` (không nhận từ ngoài), không mở toàn bộ site. Nội dung được quản lý tại:

- `/etc/nginx/sites-available/datn-payment-ipn.conf`
- `/etc/nginx/sites-enabled/datn-payment-ipn.conf` (symlink tới file trên)

Cấu hình tương đương:

```nginx
# Managed by DATN scripts/payment-ops (payment-sandbox workflow). Do not edit manually.
server {
    listen 127.0.0.1:18081;
    server_name _;
    server_tokens off;
    client_max_body_size 1m;

    location = /api/webhooks/sepay-bank-hub {
        if ($request_method != POST) {
            return 405;
        }

        proxy_pass http://127.0.0.1:80/api/webhooks/sepay-bank-hub;
        proxy_http_version 1.1;
        proxy_set_header Host localhost;
        proxy_set_header Authorization $http_authorization;
        proxy_pass_request_headers on;
        proxy_pass_request_body on;
        proxy_connect_timeout 3s;
        proxy_read_timeout 15s;
    }

    location / {
        return 404;
    }
}
```

Đặc điểm:

- Chỉ đúng một đường dẫn `POST /api/webhooks/sepay-bank-hub`; mọi đường dẫn khác trả `404`; phương thức khác trên đúng đường dẫn trả `405`.
- Giữ nguyên `Authorization` và body request; chỉ đổi `Host` thành `localhost` khi proxy tới Nginx chính trên `127.0.0.1:80`.
- Không expose toàn bộ site khác, không thêm route khác, không sửa cấu hình Nginx đang có.
- Từ chối khi có xung đột: file ở `/etc/nginx/conf.d/datn-payment-ipn.conf`, symlink enabled trỏ nơi khác, file tồn tại nhưng nội dung khác mẫu quản lý, cổng `18081` đang có listener khác hoặc đã có `listen ...18081` trong cấu hình Nginx khác.
- Ghi file nguyên tử; sau khi ghi chạy `nginx -t`. Nếu lỗi, tự rollback (gỡ file/symlink vừa tạo) rồi báo lỗi. Reload chỉ áp dụng cho nginx; nếu reload hoặc kiểm chứng fail-closed thất bại cũng rollback. Không khởi động/dừng service khác.
- Kiểm chứng fail-closed sau reload: `GET /` trả `404`, `GET /api/webhooks/sepay-bank-hub` trả `405`, và `POST /api/webhooks/sepay-bank-hub/extra` trả `404`; chỉ chấp nhận đúng một đường dẫn IPN và đúng phương thức `POST`. Không gửi giao dịch/khóa thật qua listener trong bước cài.
- Chạy lại `ipn-setup` khi đã đúng là idempotent (không ghi lại nội dung, không reload nếu cổng đã mở).
- `ipn-remove` chỉ gỡ file/symlink đúng mẫu quản lý, kiểm `nginx -t` và reload có khôi phục symlink khi lỗi; file lạ không bị chạm.

## 3. Named Cloudflare Tunnel (operator tự quản lý DNS/token)

Workflow **không** tạo tunnel, không đăng ký DNS và không quản lý token Cloudflare. Phần này do operator thực hiện thủ công khi thiếu URL HTTPS công khai, sau khi `ipn-setup` đạt. Không đưa token vào repo, workflow, log hay ghi chú.

1. Tạo named tunnel (không dùng quick tunnel ngẫu nhiên):
   ```bash
   cloudflared tunnel create datn-payment-ipn
   ```
2. Tạo file cấu hình tunnel, chỉ có một ingress trỏ về listener loopback vừa dựng và một rule cuối `http_status:404`:
   ```yaml
   tunnel: <tunnel-id>
   credentials-file: /etc/cloudflared/<tunnel-id>.json
   ingress:
     - hostname: <ipn-hostname-operator-managed>
       service: http://127.0.0.1:18081
     - service: http_status:404
   ```
   Không dùng `service: http://localhost:80` hay wildcard; không expose toàn bộ site.
3. Đăng ký DNS do operator quản lý (cần quyền DNS của tên miền đã chọn):
   ```bash
   cloudflared tunnel route dns datn-payment-ipn <ipn-hostname-operator-managed>
   ```
4. Cài tunnel thành service bằng token do operator quản lý (ví dụ `cloudflared service install <token>` hoặc unit dùng file cấu hình trên), chỉ giữ một tiến trình cho tunnel này. Tắt tunnel không được làm gián đoạn API nội bộ vì IPN-only listener và Nginx chính vẫn chạy độc lập.
5. Kiểm tra ngoài Internet bằng URL đã công khai với khóa sai phải nhận `401`/từ chối, không gửi giao dịch thật. Lưu bằng chứng đã che dữ liệu nhạy cảm.
6. Đăng ký URL IPN với SePay Bank Hub sandbox (bước đối tác ngoài; cần Product Owner duyệt nội dung trước khi gửi) và xác nhận đúng kiểu xác thực `Authorization: Apikey` theo cấu hình được cấp. Không ghi đè webhook quản lý liên kết hay webhook SaaS.
7. Khi dừng thử nghiệm: khôi phục cấu hình IPN/khôi phục tunnel trước khi gỡ tunnel; sau đó có thể chạy `ipn-remove` để dọn listener.

Cloudflare tunnel và DNS là việc của operator; trạng thái chỉ báo boolean hiện có (`cloudflared_*`, `nginx_tls_*`) và không tự thay đổi gì.

## 4. Timer cron mỗi phút cho lệnh hết hạn

Chỉ dùng sau khi lệnh hết hạn mới của đợt thanh toán đã được triển khai và kiểm thử trên backend. `timer-install`:

- Xác minh Laravel CLI chạy được bằng runtime user và lệnh cố định `payments:expire-bank-hub` xuất hiện trong `artisan list --raw`.
- Chỉ chấp nhận đúng một lệnh cố định `payments:expire-bank-hub` (đã đăng ký trong backend); không có tham số từ workflow để chọn tên lệnh, không tự nhận diện lệnh khác. Không có trong danh sách thì từ chối cài.
- Ghi file `/etc/cron.d/datn-payment-expiry` (quyền `0644`, chủ root) chạy mỗi phút dưới user `www-data`:
  ```cron
  # Managed by DATN scripts/payment-ops (payment-sandbox workflow). Do not edit manually.
  SHELL=/bin/sh
  PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
  * * * * * www-data cd /var/www/datn/backend && /usr/bin/php artisan <verified-expiry-command> >> storage/logs/payment-expiry.log 2>&1
  ```
- Chỉ chạy duy nhất lệnh hết hạn đã xác minh, không chạy `schedule:run`, không chạy các task khác, không sửa `/etc/cron.d/datn-scheduler` hay service sẵn có. Lưu ý backend cũng đã đăng ký `payments:expire-bank-hub` trong `routes/console.php`, nên timer riêng này là lựa chọn thay thế khi muốn chạy độc lập không qua `schedule:run`; operator không bật cả hai nếu muốn tránh chạy trùng.
- Idempotent: file đã đúng mẫu thì báo `expiry_timer=managed`; file tồn tại nhưng khác mẫu thì từ chối ghi đè.
- `timer-remove` chỉ xóa khi file khớp đúng mẫu quản lý (marker, 3 dòng cấu hình, lệnh đúng mẫu); vắng file là no-op. Không thay đổi scheduler khác.

## 5. An toàn và phạm vi

- Không ghi `.env` hoặc config cache; muốn bật/tắt `SEPAY_BANK_HUB_*` phải làm theo quy trình cấu hình được duyệt riêng, không nằm trong workflow này.
- Không chạy migration, không tạo/khôi phục dữ liệu, không gọi SePay sandbox trực tiếp, không gửi IPN hợp lệ.
- Không đụng service khác (php-fpm, PostgreSQL, PgBouncer, queue worker, tunnel của dịch vụ khác).
- Workflow và script từ chối mọi tham số/đường dẫn ngoài giao thức đã định; log chỉ là cờ boolean hoặc token trạng thái an toàn.

## 6. Hóa đơn dịch vụ SaaS sandbox (SePay Bank Hub)

Phần này chỉ dùng tài khoản và giao dịch **SePay Bank Hub sandbox** cho hóa đơn dịch vụ của nền tảng, tách hoàn toàn khỏi thanh toán đơn hàng của cửa hàng. Không thu tiền thật.

### Biến môi trường

Cấu hình trong `.env` (mẫu ở `.env.example`):

| Biến | Ý nghĩa |
|---|---|
| `SEPAY_SAAS_ENVIRONMENT` | Bắt buộc `sandbox`. Giá trị khác sẽ fail closed, hóa đơn không được ghi nhận thanh toán. |
| `SEPAY_SAAS_WEBHOOK_SECRET` | Bí mật ký webhook SaaS hiện có `POST /api/webhooks/sepay-saas` (giữ nguyên hợp đồng cũ). |
| `SEPAY_SAAS_SIMULATION_ENABLED` | Cờ bật nút/API mô phỏng hóa đơn SaaS. Mặc định `false`. |
| `PLATFORM_SAAS_BANK_ACCOUNT_XID` | XID tài khoản ngân hàng nền tảng đã liên kết SePay Bank Hub sandbox. Có thể dùng chung tài khoản sandbox với cửa hàng miễn là tham chiếu trong giao dịch tách biệt tuyệt đối. |
| `PLATFORM_SAAS_BANK_BIN`, `PLATFORM_SAAS_BANK_NAME`, `PLATFORM_SAAS_BANK_ACCOUNT`, `PLATFORM_SAAS_BANK_HOLDER` | Thông tin VietQR sandbox cho hướng dẫn thanh toán và xác minh số tài khoản nền tảng. |
| `SEPAY_CLIENT_ID`, `SEPAY_CLIENT_SECRET`, `SEPAY_BANK_HUB_IPN_KEY` | Thông tin xác thực dùng chung transport Bank Hub sandbox và xác thực IPN `Authorization: Apikey ...`. |

`PLATFORM_SAAS_BANK_ACCOUNT_XID` phải là UUID hợp lệ. Tài khoản sandbox có thể đồng thời nhận đơn hàng của cửa hàng, nhưng phân luồng dựa trên **tham chiếu tách biệt** chứ không chỉ XID:

- Giao dịch chỉ có một mã đơn hợp lệ `BH{connection_id}X{16hex}` đi vào luồng đối soát đơn hàng hiện có, kể cả khi `bank_account_xid` và số tài khoản trùng tài khoản nền tảng.
- Giao dịch chỉ được coi là hóa đơn dịch vụ khi đồng thời: `bank_account_xid` khớp `PLATFORM_SAAS_BANK_ACCOUNT_XID`, `account_number` khớp chính xác `PLATFORM_SAAS_BANK_ACCOUNT`, và nội dung có duy nhất một mã hóa đơn (`invoice_number`) rõ ràng.
- Payload có cả tham chiếu đơn hàng và hóa đơn (mixed) không thanh toán cả hai. Không có cơ chế fallback chỉ dựa vào số tiền.
- `account_number` hoặc XID không khớp, tham chiếu hóa đơn mơ hồ/không tồn tại thì hóa đơn giữ `pending`, không ghi giao dịch.

### Hợp đồng merchant

- `GET /api/subscription/invoices/{invoice}` (chủ cửa hàng hoặc admin cùng shop): giữ nguyên các trường cũ và bổ sung ở cấp đầu dòng `can_simulate` (boolean) và `can_download_pdf` (boolean). `can_simulate` chỉ `true` khi bật cờ sandbox, đúng chủ cửa hàng, hóa đơn đang `pending`, chưa hết hạn, đủ điều kiện thanh toán sandbox, cấu hình QR nền tảng đủ (`bank_bin`, `account_number`, `account_holder`) và chưa có lần mô phỏng đang chờ/đã nhận/không chắc chắn.
- `POST /api/subscription/invoices/{invoice}/simulate` (chỉ chủ cửa hàng, không body, có throttle): gọi `POST /transaction/create` của SePay Bank Hub sandbox với `bank_account_xid = PLATFORM_SAAS_BANK_ACCOUNT_XID`, `transfer_type = credit`, `amount` và `transaction_content = invoice_number` do server suy ra. Trả HTTP `202` với hóa đơn vẫn `pending`; gọi lặp khi đã gửi/đang xử lý trả `202` kèm `duplicate = true`, không gọi SePay lần hai. Nút mô phỏng **không bao giờ** đánh dấu hóa đơn đã thanh toán.
- `GET /api/subscription/invoices/{invoice}/pdf`: chỉ chủ cửa hàng hoặc admin cùng shop, chỉ hóa đơn `paid`, trả file PDF A4 tiếng Việt (DejaVu Sans) tiêu đề “Hóa đơn dịch vụ”, có nhãn Sandbox riêng, tên cửa hàng, gói, kỳ thanh toán, tạm tính, giảm giá, tổng cộng, mã tham chiếu, ngày thanh toán và ghi chú không phải hóa đơn GTGT. Hóa đơn chưa thanh toán trả `409` `code=invoice_not_paid`.

### Xác nhận thanh toán qua IPN

- Dùng lại endpoint đã xác thực `POST /api/webhooks/sepay-bank-hub` (`Authorization: Apikey <SEPAY_BANK_HUB_IPN_KEY>`). Payload được kiểm `transfer_type`, `transaction_id`, `bank_account_xid`, `account_number`, `amount`, `currency` tùy chọn, `content`/`payment_code`.
- Luồng SaaS chỉ xử lý khi XID nền tảng khớp, số tài khoản nền tảng khớp chính xác và tham chiếu hóa đơn rõ ràng; yêu cầu giao dịch `credit`, số tiền **VND nguyên chính xác** (không làm tròn phần thập phân), đúng `invoice_number` và đúng `currency` (mặc định `VND`), rồi gọi `BillingService::applyGatewayEvent` với provider `sepay_bank_hub_saas`.
- Xử lý khóa/idempotent theo `(provider, event_id)` với `event_id = transaction_id`: IPN lặp của cùng provider không tạo giao dịch thứ hai; giao dịch khác cho hóa đơn đã `paid` trả `duplicate_payment`; sai tiền/nội dung/tiền tệ/số tiền không nguyên ghi `saas_payment_reconciliations` và giữ hóa đơn `pending`; giao dịch `debit` bị bỏ qua, không ghi tiền. Hóa đơn chỉ chuyển `paid` sau khi IPN hợp lệ được xử lý; gia hạn/đổi gói theo đúng `BillingService` hiện có.
- Webhook SaaS cũ `POST /api/webhooks/sepay-saas` và luồng Bank Hub sandbox của đơn hàng được giữ nguyên. Không có cuộc gọi nhà cung cấp thật khi kiểm thử: dùng HTTP fake và SQLite cô lập.
