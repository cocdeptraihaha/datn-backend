# Deploy backend lên VPS (GitHub Actions)

Mô hình hiện tại: **chỉ backend + PostgreSQL + PgBouncer trên VPS**, frontend Next.js chạy local.
Pipeline nằm ở `.github/workflows/deploy.yml`.

- Push lên `main` → chạy `Test` (test + Pint) → `Deploy to VPS` **chỉ khi** variable `VPS_AUTO_DEPLOY == true`. Mặc định tắt cho tới khi VPS sẵn sàng.
- Chạy tay **Actions → Deploy backend → Run workflow**, chọn `mode`:
  - `check` (mặc định): chỉ SSH kiểm tra trạng thái, **không đổi gì** trên app.
  - `deploy`: chạy `Test` rồi deploy ngay, chỉ cho nhánh `main`.

Codex chỉ bật `VPS_AUTO_DEPLOY` sau khi `mode = check` xác nhận VPS đã sẵn sàng. Trước đó, push lên `main` chỉ chạy `Test`.

Workflow chỉ dùng **repository secrets** (hoặc environment secrets của environment `production`). Không cần bật reviewer hay branch protection bắt buộc để chạy. Nên bật khi repo mở rộng, nhưng không bắt buộc.

## 1. GitHub secrets và variables

Vào **Settings → Secrets and variables → Actions**.

Tab **Secrets** → **New repository secret**. Nhập trực tiếp trên GitHub, không gửi qua chat hay file:

| Secret | Bắt buộc | Ý nghĩa |
|---|---|---|
| `VPS_HOST` | Có | IP hoặc domain VPS |
| `VPS_USER` | Có | user SSH, ví dụ `deploy` |
| `VPS_PASSWORD` | Một trong hai | mật khẩu SSH của `VPS_USER` |
| `VPS_SSH_KEY` | Một trong hai | nội dung private key (thay cho `VPS_PASSWORD`) |
| `VPS_PORT` | Không | cổng SSH, mặc định `22` |
| `VPS_SSH_PASSPHRASE` | Không | passphrase của private key nếu có |
| `VPS_HOST_FINGERPRINT` | Không | fingerprint host key để chặn MITM, ví dụ `SHA256:...` |

Cần **ít nhất một** trong `VPS_PASSWORD` hoặc `VPS_SSH_KEY`. Workflow kiểm tra sớm và báo tên secret thiếu, không in giá trị.

Tab **Variables** (tùy chọn):

| Variable | Mặc định | Ý nghĩa |
|---|---|---|
| `VPS_DEPLOY_PATH` | `/var/www/datn/backend` | thư mục code, phải tuyệt đối |
| `VPS_PHP_FPM_SERVICE` | `php8.3-fpm` | tên service reload |
| `VPS_HEALTHCHECK_URL` | trống | URL `/up` để probe sau deploy, phải là root host, không query string, ví dụ `https://example.com/up` |
| `VPS_AUTO_DEPLOY` | tắt | đặt `true` để push lên `main` tự deploy. Codex bật sau khi `check` xác nhận VPS sẵn sàng |

## 2. Chuẩn bị VPS (một lần)

Ubuntu 24.04, chạy bằng user có sudo. Lệnh cài runtime (gói `php8.3-pgsql` cung cấp extension `pdo_pgsql`):

```bash
sudo apt update
sudo apt install -y nginx git composer \
  php8.3-fpm php8.3-cli php8.3-mbstring php8.3-xml php8.3-curl \
  php8.3-zip php8.3-pgsql php8.3-bcmath php8.3-gd php8.3-intl
```

**Dùng lại PostgreSQL và PgBouncer có sẵn**, không cài lại, không tạo cluster mới. Kiểm tra trước:

```bash
sudo systemctl status postgresql pgbouncer --no-pager
```

User deploy và thư mục code:

```bash
sudo adduser --disabled-password --gecos "" deploy
sudo usermod -aG www-data deploy
sudo mkdir -p /var/www/datn
sudo chown deploy:www-data /var/www/datn
```

> PostgreSQL + PgBouncer cùng máy: giữ `pool_mode = session` và `default_pool_size >= 2 x số request đồng thời tối đa` (mỗi request Laravel giữ 2 connection: central + tenant). Chi tiết sự cố và số đo: `context.md`.

### 2.1. SSH cho GitHub Actions

Chọn **một** cách xác thực. Cách key (khuyến nghị):

```powershell
ssh-keygen -t ed25519 -f $env:USERPROFILE\.ssh\datn_vps_deploy -C "github-actions-datn"
```

- `datn_vps_deploy.pub` → thêm vào `/home/deploy/.ssh/authorized_keys` trên VPS.
- `datn_vps_deploy` (private key) → secret `VPS_SSH_KEY`.
- Nếu key có passphrase, lưu passphrase vào secret `VPS_SSH_PASSPHRASE`.

Cách mật khẩu: đặt `VPS_PASSWORD`, bỏ trống `VPS_SSH_KEY`. Server phải cho `VPS_USER` đăng nhập bằng mật khẩu qua SSH.

### 2.2. Clone repo trên VPS

Repo private thì tạo **Deploy key read-only** trong GitHub repo, gắn cho user `deploy`:

```bash
sudo -u deploy ssh-keygen -t ed25519 -f /home/deploy/.ssh/github_deploy -N ""
sudo -u deploy cat /home/deploy/.ssh/github_deploy.pub   # dán vào GitHub > Settings > Deploy keys
```

```bash
sudo -u deploy -H bash -c 'cat >> ~/.ssh/config <<EOF
Host github.com
  IdentityFile ~/.ssh/github_deploy
  IdentitiesOnly yes
EOF'
sudo -u deploy git clone git@github.com:<org>/datn-backend.git /var/www/datn/backend
```

`VPS_DEPLOY_PATH` phải trỏ đúng thư mục clone này và là gốc của một Git work tree trên nhánh `main`.

### 2.3. `.env` production (nhập trên VPS)

Tạo `/var/www/datn/backend/.env` trực tiếp trên VPS bằng editor. Không commit, không đưa vào secret, workflow chỉ **kiểm tra file tồn tại**, không đọc nội dung. Tối thiểu:

```dotenv
APP_NAME=DATN
APP_ENV=production
APP_DEBUG=false
APP_KEY=
APP_URL=https://example.com

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=6432
DB_DATABASE=<db-name>
DB_USERNAME=<db-user>
DB_PASSWORD=<db-password>
DB_SSLMODE=disable
TENANCY_TEMPLATE_CONNECTION=pgsql

TENANCY_ROOT_DOMAIN=example.com
TENANCY_PLATFORM_DOMAIN=platform.example.com
TENANCY_SCHEMA_CHECK=cached

QUEUE_CONNECTION=database
```

`APP_KEY` cho app dùng chung DB đang chạy **lấy từ app hiện tại**, nhập riêng trên VPS, không tạo lại. Chỉ chạy `key:generate` cho app hoàn toàn mới, chưa có dữ liệu mã hóa nào.

Khởi tạo lần đầu (chỉ khi `.env` đã đúng). Cài dependency trước mọi lệnh Artisan:

```bash
cd /var/www/datn/backend
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
sudo chown -R www-data:www-data storage bootstrap/cache
sudo find storage bootstrap/cache -type d -exec chmod 2770 {} +
sudo find storage bootstrap/cache -type f -exec chmod 660 {} +
sudo -u www-data php artisan storage:link
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan tenants:migrate --force
```

Lỗi `HTTP /up` trả `500` thường do `www-data` không ghi được `storage/logs`, `storage/framework/cache`, `storage/framework/views`, `bootstrap/cache`. Giữ chủ sở hữu `www-data:www-data`, thư mục `2770`, tệp `660`, rồi reload `php8.3-fpm`.

Chạy Composer bằng user root, ví dụ lần cài đầu trên VPS, thêm tiền tố `COMPOSER_ALLOW_SUPERUSER=1`:

```bash
cd /var/www/datn/backend
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
```

Đây là provisioning có chủ đích của chủ dự án. Workflow tự đặt `COMPOSER_ALLOW_SUPERUSER=1` khi SSH bằng root, còn user thường giữ nguyên hành vi.

### 2.4. Quyền reload PHP-FPM cho deploy user

Nếu SSH bằng user không phải root, workflow chạy `sudo -n /usr/bin/systemctl reload <service>` (không hỏi mật khẩu). User `deploy` cần đúng một quyền này:

```bash
echo 'deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.3-fpm' \
  | sudo tee /etc/sudoers.d/datn-deploy
sudo chmod 440 /etc/sudoers.d/datn-deploy
```

Đổi `php8.3-fpm` cho khớp `VPS_PHP_FPM_SERVICE`. Không cấp thêm quyền sudo khác.

### 2.5. nginx (localhost qua SSH tunnel)

Topology dev: backend chỉ nghe nội bộ, frontend local vào qua SSH forward `18000` → VPS `127.0.0.1:80`. Không mở port ra ngoài.

`/etc/nginx/sites-available/datn-api`:

```nginx
server {
    listen 127.0.0.1:80;
    server_name localhost;

    root /var/www/datn/backend/public;
    index index.php;
    client_max_body_size 25m;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/datn-api /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

Khi mở domain công khai sau này, thêm `server_name` và TLS riêng. Với dev hiện tại, health URL nội bộ là `http://127.0.0.1/up` với `Host: localhost`.

### 2.6. Queue worker + scheduler

`/etc/systemd/system/datn-queue.service`:

```ini
[Unit]
Description=DATN Laravel queue worker
After=network.target postgresql.service

[Service]
User=www-data
Group=www-data
WorkingDirectory=/var/www/datn/backend
Restart=always
RestartSec=5
ExecStart=/usr/bin/php artisan queue:work --sleep=3 --tries=3 --max-time=3600

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now datn-queue
```

Scheduler qua cron của user `www-data`, tệp `/etc/cron.d/datn-scheduler`:

```cron
* * * * * www-data cd /var/www/datn/backend && /usr/bin/php artisan schedule:run >> storage/logs/schedule.log 2>&1
```

```bash
sudo chown root:root /etc/cron.d/datn-scheduler
sudo chmod 644 /etc/cron.d/datn-scheduler
```

System Health dùng **một scheduler của backend**, không phụ thuộc việc mở trang. Kiểm tra `php artisan schedule:list` có `system-health:collect` mỗi phút và VPS thực sự chạy cron trên (hoặc một schedule worker tương đương, không bật đồng thời cả hai). CLI và web phải dùng chung cache ứng dụng. Deploy backend trước frontend. Đối chiếu hai thời điểm snapshot liên tiếp để xác minh máy đang lấy mẫu; bản ghi cũ hoặc thiếu không chứng minh hệ thống khỏe. Tính năng không cần thêm daemon hay schema migration.

## 3. Deploy đầu tiên

1. Nhập secrets và variables ở mục 1.
2. **Actions → Deploy backend → Run workflow**, chọn `mode = check` rồi chạy.
3. Đọc log `Check VPS readiness`. Log chỉ báo cờ `present`/`missing`/`active`/`ok`/`fail`/`yes`/`no`, không in host, user, địa chỉ mạng, tên DB hay giá trị nào. Các cờ gồm `distro_id`/`distro_version`, PHP, Composer, `app_dir`, `git_checkout`, `env_file`, `vendor_autoload`, `app_health` (curl nội bộ `127.0.0.1/up` với `Host: localhost`), `php_fpm_service`, `nginx`/`nginx_service`, `postgresql_service`, `pgbouncer_service`, `queue_service`, `cron_service`, `scheduler_config`, `root_or_passwordless_sudo`. Mode `check` chỉ đọc, không cài gói, không chạy migration hay đổi app.
4. Sửa phần còn thiếu cho tới khi `check` đạt.
5. Chạy lại với `mode = deploy`.

Từ lần sau, push lên `main` tự chạy `Test` → `Deploy`. Deploy thủ công với `mode = deploy` giữ nguyên gate `Test`.

## 4. Workflow làm gì

### Job `Test` (chạy khi push hoặc `mode = deploy`)

1. PHP 8.3 + `composer install` + `php artisan test` (SQLite theo `phpunit.xml`).
2. `composer lint` (Pint theo `scripts.lint`, đã loại `bootstrap/cache` sinh tự động).

Job `deploy` có `needs: test`, nên không chạy nếu test hoặc Pint fail. Mode `check` **không** chạy job `Test`.

### Job `Deploy to VPS`

Kiểm tra secret và biến sớm với lỗi chung, dễ xử lý. Deploy thủ công chỉ cho nhánh `main`. Sau đó SSH và làm đúng thứ tự.

Bước sẵn sàng trước khi đụng Git hay app, dừng ngay với thông báo chung nếu thiếu:

```bash
# PHP >= 8.3, composer, extension pdo_pgsql
# file .env có sẵn trên server (chỉ kiểm tra tồn tại, không đọc)
# service PHP-FPM đang active
# quyền reload service: root dùng systemctl, nonroot dùng sudo -n, không sudo tương tác
# SSH bằng root: xác minh runuser/www-data đọc được php và .env, Artisan chạy qua runuser -u www-data -- php artisan
# nhánh hiện tại là main, đúng gốc repo
# origin khớp github.repository (SSH hoặc HTTPS)
# không có file tracked bẩn
```

Chỉ sau khi qua bước trên mới cập nhật code và deploy:

```bash
git fetch --prune origin
# từ chối nếu commit đã test không có sau fetch
# nếu HEAD chưa bằng commit đã test: chỉ fast-forward tới commit đó
# từ chối nếu local đang ahead hoặc diverged, không reset, không clean
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
# root: chown -R www-data:www-data storage bootstrap/cache, thư mục 2770, tệp 660
runuser -u www-data -- php artisan migrate --force
runuser -u www-data -- php artisan tenants:migrate --force
runuser -u www-data -- php artisan optimize
runuser -u www-data -- php artisan queue:restart
sudo -n /usr/bin/systemctl reload "$VPS_PHP_FPM_SERVICE"
```

Sau đó, nếu có `VPS_HEALTHCHECK_URL`, probe bằng `curl --ipv4 --noproxy '*'`, thử tối đa 3 lần cách 2 giây để chờ FPM khởi động. Chỉ in mã HTTP (`healthcheck_http: <mã>`), không in URL. Lỗi HTTP hoặc hết lượt thử thì exit 1.

Đặc điểm an toàn:

- Deploy **đúng commit đã qua test** (`github.sha`), không reset/clean, nên giữ nguyên `.env`, `APP_KEY`, PostgreSQL/PgBouncer và `storage`.
- `VPS_DEPLOY_PATH` phải tuyệt đối và trùng gốc Git work tree. `VPS_PHP_FPM_SERVICE` chỉ nhận chữ, số, `.`, `_`, `-`.
- Giá trị biến được truyền qua `envs` và luôn quote trong script, không nội suy trực tiếp biểu thức vào shell. Shell dùng `set -euo pipefail` để lỗi dừng ngay. Không dùng `script_stop` vì bản drone-ssh của action tách từng dòng và chèn kiểm tra trạng thái, làm hỏng cú pháp Bash nhiều dòng như `case`/hàm.
- `concurrency` nhóm `deploy-backend`, `cancel-in-progress: false` để các lần deploy không chồng lấn.
- Không `echo`, không `env`, không `cat .env`, không `set -x` với giá trị secret. Không in host, user, địa chỉ mạng hay Git remote.

## 5. Vận hành và rollback

- Migration phải **tương thích code cũ** (thêm cột nullable/default, không drop/rename trong cùng lần deploy) để nếu lỗi giữa chừng, code cũ vẫn chạy.
- `tenants:migrate` lặp qua **tất cả tenant**, nên khi nhiều tenant chạy ngoài giờ cao điểm.
- Backup trước deploy (dùng PostgreSQL có sẵn):
  ```bash
  sudo -u postgres pg_dump -Fc <db-name> > /var/backups/datn-$(date +%F-%H%M).dump
  ```
- Rollback code bằng **revert commit đã review**, rồi để pipeline test và deploy forward như bình thường. Workflow chỉ fast-forward tới commit đã test, nên không reset hay trỏ về commit cũ trên VPS.
- Migration phải tương thích ngược để revert commit đủ để code cũ chạy an toàn.
- Nếu dữ liệu hỏng, lập **kế hoạch phục hồi DB riêng**, xác nhận trước khi chạy. Bản dump ở trên là điểm khôi phục, không phải lệnh chạy tự động trong rollback.
- Kiểm tra sau deploy:
  ```bash
  curl -fsS https://example.com/up
  sudo systemctl status datn-queue --no-pager | head
  sudo tail -n 50 /var/www/datn/backend/storage/logs/laravel.log
  ```

## 6. Frontend local trỏ về API trên VPS

Product Owner chọn frontend local và backend trên VPS qua SSH tunnel. Lần chạy `mode = check` xác nhận máy dùng Ubuntu 24.04 và PHP 8.3.

- Backend `.env` trên VPS dùng `TENANCY_ROOT_DOMAIN=localhost`, `TENANCY_PLATFORM_DOMAIN=platform.localhost`, `APP_URL=http://localhost:18000`, `FRONTEND_URL=http://localhost:3000`.
- SSH forward cổng local `18000` tới `127.0.0.1:80` trên VPS.
- `APP_KEY` dùng lại từ app có DB hiện hữu, nhập riêng trên VPS, không tạo lại.

Trong `frontend/.env.local`:

```dotenv
NEXT_PUBLIC_API_BASE_URL=http://localhost:18000/api
BACKEND_API_URL=http://localhost:18000/api
```

- `NEXT_PUBLIC_API_BASE_URL` dùng cho browser.
- `BACKEND_API_URL` dùng cho SSR (site pages), phải là URL tuyệt đối.

Địa chỉ SSH (host, user, port) nhập riêng trong terminal của bạn, không ghi vào tài liệu. SSH tunnel phải đang chạy mỗi khi frontend gọi API. Khởi động lại `npm run dev` sau khi sửa env, không đặt hai biến này trong `.env` của backend VPS.

Khớp host là bắt buộc vì `EnsureHostScope` kiểm tra `Host` thật của request. API admin chỉ nhận đúng `TENANCY_ROOT_DOMAIN` (hoặc `127.0.0.1`), API platform chỉ nhận `TENANCY_PLATFORM_DOMAIN`. Header `X-Tenant-Id` chọn cửa hàng nhưng **không** vượt qua kiểm tra host. Với storefront, `X-Tenant-Host` chỉ nhận domain đã đăng ký dưới root domain cấu hình của backend.

Vì vậy frontend local phải dùng đúng host/domain backend chấp nhận, hoặc map qua DNS/`hosts` hay SSH tunnel khớp domain đó. Chỉ báo end-to-end thành công khi host alignment đã đúng. Kiểm tra `check` mới xác nhận runtime VPS, **chưa** chứng minh E2E trên `platform.localhost`. Phạm vi được duyệt là backend only, frontend giữ local.

### 6.1. Gọi API qua HTTPS `https://api.tenantify.id.vn/api`

Khi chuyển sang topology domain thật (root `tenantify.id.vn`, platform `platform.tenantify.id.vn`, storefront `*.tenantify.id.vn`), backend thêm host API riêng `api.tenantify.id.vn` nhận cả `admin`, `auth`, `platform` qua `EnsureHostScope` (`TENANCY_API_DOMAIN`). Ingress vào VPS dùng Cloudflare Tunnel riêng (`datn-api`) trỏ `api.tenantify.id.vn` → `http://127.0.0.1:80`.

`.env` production trên VPS:

```dotenv
APP_URL=https://api.tenantify.id.vn
FRONTEND_URL=https://tenantify.id.vn
TENANCY_ROOT_DOMAIN=tenantify.id.vn
TENANCY_PLATFORM_DOMAIN=platform.tenantify.id.vn
TENANCY_API_DOMAIN=api.tenantify.id.vn
TRUSTED_PROXIES=127.0.0.1
SANCTUM_STATEFUL_DOMAINS=tenantify.id.vn,platform.tenantify.id.vn,api.tenantify.id.vn,localhost:3000
CORS_ALLOWED_ORIGINS=https://tenantify.id.vn,https://platform.tenantify.id.vn,http://localhost:3000
```

Sau khi đổi `.env`, chạy `php artisan optimize` và reload php-fpm. Domain tenant đang dùng `<slug>.localhost` được chuyển sang `<slug>.tenantify.id.vn` bằng lệnh idempotent (giữ nguyên domain cũ để rollback). Lệnh kiểm tra trước cả bảng `domains` và `tenant_domains` cùng các host trung tâm bị cấm; nếu có xung đột (kể cả `--dry-run`) lệnh dừng với mã khác 0 trước khi ghi, và lần chạy sau tự bổ sung mirror `tenant_domains` nếu lần trước đã ghi `domains`:

```bash
php artisan tenancy:rebase-domains --from=localhost --to=tenantify.id.vn --dry-run
php artisan tenancy:rebase-domains --from=localhost --to=tenantify.id.vn
```

Frontend đặt `NEXT_PUBLIC_API_BASE_URL` và `BACKEND_API_URL` thành `https://api.tenantify.id.vn/api`, cùng `NEXT_PUBLIC_ROOT_DOMAIN=tenantify.id.vn` và `NEXT_PUBLIC_PLATFORM_DOMAIN=platform.tenantify.id.vn` (không còn cần SSH tunnel 18000). Mode `VPS` của `start-dev.bat` ghi các giá trị HTTPS này và chỉ chạy frontend; mode `Local` giữ `http://localhost:8000/api`, root `localhost`, platform `platform.localhost`. Tunnel và script vận hành ở `scripts/api-tunnel/` với workflow thủ công `api-tunnel.yml` (operations `status | install | stop`, secret `API_TUNNEL_TOKEN`); preflight kiểm `GET /up` trả 200 và `POST /api/auth/login` rỗng trả 422 qua Host `api.tenantify.id.vn`.
