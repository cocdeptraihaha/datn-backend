# Deploy backend lên VPS (GitHub Actions)

Mô hình hiện tại: **chỉ backend + PostgreSQL + PgBouncer trên VPS**, frontend Next.js chạy local.
Pipeline nằm ở `.github/workflows/deploy.yml`: push lên `main` → chạy test → SSH vào VPS deploy.

Thay các placeholder khi làm thật:

| Placeholder | Ý nghĩa |
|---|---|
| `<vps-ip>` | IP VPS |
| `example.com` | domain chính (root domain) |
| `/var/www/datn/backend` | thư mục code trên VPS |
| `deploy` | user SSH deploy |
| `php8.3-fpm` | service PHP-FPM (đổi nếu VPS dùng bản khác) |

## 1. Chuẩn bị VPS (một lần)

Ubuntu 24.04, chạy bằng user có sudo:

```bash
sudo apt update
sudo apt install -y nginx git composer \
  php8.3-fpm php8.3-cli php8.3-mbstring php8.3-xml php8.3-curl \
  php8.3-zip php8.3-pgsql php8.3-bcmath php8.3-gd php8.3-intl \
  postgresql pgbouncer

# user deploy (không cần mật khẩu đăng nhập, chỉ SSH key)
sudo adduser --disabled-password --gecos "" deploy
sudo usermod -aG www-data deploy

sudo mkdir -p /var/www/datn
sudo chown deploy:www-data /var/www/datn
```

> PostgreSQL + PgBouncer trên cùng máy: bắt buộc `pool_mode = session` và `default_pool_size >= 2 x số request đồng thời tối đa` (mỗi request Laravel giữ 2 connection: central + tenant). Chi tiết sự cố và số đo: `context.md`.

### 1.1. Key SSH cho GitHub Actions

Trên máy local tạo keypair chỉ dùng cho CI:

```powershell
ssh-keygen -t ed25519 -f $env:USERPROFILE\.ssh\datn_vps_deploy -C "github-actions-datn"
```

- Nội dung `datn_vps_deploy.pub` → thêm vào `/home/deploy/.ssh/authorized_keys` trên VPS.
- Nội dung `datn_vps_deploy` (private key) → GitHub secret `VPS_SSH_KEY`.

### 1.2. Clone repo trên VPS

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

### 1.3. `.env` production

Tạo `/var/www/datn/backend/.env` (không commit), tối thiểu:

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

```bash
cd /var/www/datn/backend
sudo -u deploy php artisan key:generate
sudo -u deploy php artisan storage:link
sudo chown -R deploy:www-data storage bootstrap/cache
sudo find storage -type d -exec chmod 775 {} \;
sudo find storage -type f -exec chmod 664 {} \;
```

Chạy central migration + tenant migration lần đầu (sau khi backup):

```bash
sudo -u deploy php artisan migrate --force
sudo -u deploy php artisan tenants:migrate --force
```

### 1.4. Quyền reload PHP-FPM cho deploy user

```bash
echo 'deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.3-fpm' \
  | sudo tee /etc/sudoers.d/datn-deploy
sudo chmod 440 /etc/sudoers.d/datn-deploy
```

### 1.5. nginx (API only, wildcard subdomain cho tenant)

`/etc/nginx/sites-available/datn-api`:

```nginx
server {
    listen 80;
    server_name example.com *.example.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    http2 on;
    server_name example.com *.example.com;

    root /var/www/datn/backend/public;
    index index.php;
    client_max_body_size 25m;

    ssl_certificate     /etc/letsencrypt/live/example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/example.com/privkey.pem;

    location /api/ {
        try_files $uri /index.php?$query_string;
    }

    location = /up {
        try_files $uri /index.php?$query_string;
    }

    # file media upload (storage:link)
    location /storage/ {
        try_files $uri =404;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }

    location / {
        return 404; # backend chỉ phục vụ API; frontend deploy sau
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/datn-api /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

TLS wildcard bắt buộc dùng DNS-01 challenge, ví dụ Cloudflare:

```bash
sudo certbot certonly --dns-cloudflare -d example.com -d '*.example.com'
```

Laravel đã có CORS mặc định cho `api/*` với bearer token, nên frontend local gọi chéo origin được.

### 1.6. Queue worker + scheduler

`/etc/systemd/system/datn-queue.service`:

```ini
[Unit]
Description=DATN Laravel queue worker
After=network.target postgresql.service

[Service]
User=deploy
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

Cron (user `deploy`):

```cron
* * * * * cd /var/www/datn/backend && /usr/bin/php artisan schedule:run >> storage/logs/schedule.log 2>&1
```

## 2. GitHub secrets

Repo `datn-backend` → Settings → Secrets and variables → Actions:

| Secret | Giá trị |
|---|---|
| `VPS_HOST` | `<vps-ip>` hoặc domain |
| `VPS_USER` | `deploy` |
| `VPS_SSH_KEY` | private key tạo ở mục 1.1 |
| `VPS_PORT` | `22` (bỏ trống cũng được, workflow mặc định 22) |

Quy tắc chống lộ secret:

- Đặt secrets ở **Environment `production`** (Settings → Environments) thay vì repo-level, bật Required reviewers cho environment, và giới hạn deployment branch `main`.
- Bật branch protection cho `main`: bắt buộc PR + job `Test` pass trước khi merge (workflow có quyền deploy nên thay đổi workflow cũng phải qua review).
- Không bao giờ `echo`, `env`, `cat .env` hay bật `set -x` với giá trị secret trong workflow/script — log SSH được đẩy về GitHub Actions.
- Không đưa secret vào `script` chạy trên VPS; script chỉ đọc `.env` sẵn có trên server.
- Trên VPS đặt `APP_DEBUG=false` để stack trace không in DB password/APP_KEY ra log deploy.
- `git remote` trên VPS dùng SSH deploy key (mục 1.2), không dùng HTTPS kèm token — token có thể lộ trong thông báo lỗi `git pull` (output chạy trên VPS vẫn về log Actions).
- GitHub chỉ mask đúng giá trị secret gốc; giá trị bị biến đổi (base64, cắt chuỗi) sẽ không được mask.
- Action bên thứ ba phải pin commit SHA (workflow hiện pin `appleboy/ssh-action` v1.2.0 theo SHA); nâng version bằng tay.
- Xoay vòng SSH key định kỳ và ngay khi nghi lộ; giữ `deploy` user chỉ có sudo đúng 1 lệnh reload `php8.3-fpm`.
- Bật secret scanning + push protection của GitHub cho repo.

## 3. Workflow làm gì

Push lên `main`:

1. **Test**: PHP 8.3 + `composer install` + `php artisan test` (SQLite in-memory theo `phpunit.xml`).
2. **Deploy** (chỉ khi test pass, qua `appleboy/ssh-action`):
   ```bash
   cd /var/www/datn/backend
   git pull --ff-only origin main
   composer install --no-dev --optimize-autoloader
   php artisan migrate --force
   php artisan tenants:migrate --force
   php artisan optimize
   php artisan queue:restart
   sudo systemctl reload php8.3-fpm
   ```

Muốn deploy không tự chạy migration: xoá 2 dòng `migrate`/`tenants:migrate` khỏi workflow.

## 4. Migration tự động: nên hay không

Khuyến nghị: **bật, nhưng có điều kiện**:

- Luôn có backup trước deploy:
  ```bash
  sudo -u postgres pg_dump -Fc <db-name> > /var/backups/datn-$(date +%F-%H%M).dump
  ```
  Đặt cron backup hằng ngày, giữ 7 bản:
  ```cron
  0 2 * * * sudo -u postgres pg_dump -Fc <db-name> > /var/backups/datn-$(date +\%F).dump
  0 3 * * * find /var/backups -name 'datn-*.dump' -mtime +7 -delete
  ```
- Migration phải **tương thích code cũ** (thêm cột nullable/default; không drop/rename trong cùng lần deploy) để nếu deploy lỗi giữa chừng, code cũ vẫn chạy.
- `tenants:migrate` lặp qua **tất cả tenant**; khi số tenant nhiều, chạy ngoài giờ cao điểm.
- Workflow dùng `script_stop: true` + `set -e`: migration fail thì các bước sau (optimize, reload) không chạy.
- Lần deploy đầu nên chạy tay từng bước trên VPS để chắc `.env`/quyền đúng, sau đó mới bật pipeline.

Rollback khi migration hỏng:

```bash
cd /var/www/datn/backend
sudo -u deploy git reset --hard <commit-truoc-do>
sudo -u postgres pg_restore -d <db-name> --clean --if-exists /var/backups/<file>.dump
sudo -u deploy php artisan optimize
sudo systemctl reload php8.3-fpm
```

## 5. Frontend local trỏ về API trên VPS

Frontend dùng `NEXT_PUBLIC_API_BASE_URL` (fallback `:8000` cho dev). Trong `frontend/.env.local`:

```dotenv
NEXT_PUBLIC_API_BASE_URL=https://example.com/api
```

Khởi động lại `npm run dev` sau khi sửa env.

Lưu ý multi-tenant: các API **admin** xác định tenant bằng `X-Tenant-Id` + user nên gọi chéo host được. API **storefront của khách** xác định tenant theo `Host`, nên khi test local với backend VPS phải map host tenant (DNS/hosts) về đúng domain; cách gọn nhất là deploy frontend lên cùng VPS sau này.

## 6. Kiểm tra sau deploy

```bash
curl -fsS https://example.com/up
sudo systemctl status datn-queue --no-pager | head
sudo tail -n 50 /var/www/datn/backend/storage/logs/laravel.log
```
