# Full demo platform data

`php artisan demo:seed` provisions an isolated local demo platform for the two
storefront scenarios **Bếp Nhà** (`bep-nha`) and **Góc Số** (`goc-so`). It creates
central platform fixtures (tenants, domains, plans, users, memberships,
invitations, subscriptions, invoices and customer accounts), then asks
`Database\Seeders\FullDemoTenantSeeder` to seed tenant business data in each
tenant database.

The command is a local development tool. It is not a production seeder and it
does not touch the configured application database.

## Safety model

- The command refuses to run unless `APP_ENV` is `local` or `testing`.
- It refuses to run when the configured database driver is not `sqlite`. This is
  a fail-closed guard; the command does not read from or write to the configured
  database. Run the command with `DB_CONNECTION=sqlite` for the process if the
  normal `.env` uses PostgreSQL or MySQL.
- All demo data lives in dedicated SQLite files under a command-configured
  directory (default `storage/app/demo-platform`):
  - `central.sqlite` — central platform data.
  - `tenant-bep-nha.sqlite`, `tenant-goc-so.sqlite` — tenant databases created
    through the real tenant provisioning pipeline.
- The command refuses network-share paths, filesystem roots, symlinked
  destinations, and a directory whose `central.sqlite` would overwrite the
  configured SQLite database.
- The destination is claimed by `.datn-demo-platform.json`, written only when the
  directory is new or empty. A non-empty unmarked directory is rejected, and any
  pre-existing `central.sqlite` or tenant SQLite file is never migrated, adopted
  or overwritten. A valid marker accepts reruns in the same directory.
- It never deletes data. Cleanup is an explicit manual action.
- It never sends email, connects to a payment provider, or calls a webhook.
- The demo password comes from `DATN_DEMO_PASSWORD` or the hidden framework
  prompt. It must be 12–72 characters. It is hashed before storage and is never
  printed, logged or written to the documentation. Choose it on the first run;
  reruns preserve existing user records and do not rotate their hashes.

## Run the seeder

PowerShell example with a dedicated directory and process-local SQLite mode:

```powershell
$env:APP_ENV = 'local'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = ':memory:'
$env:DB_URL = '(null)'
$env:TENANCY_TEMPLATE_CONNECTION = 'sqlite'
$env:APP_URL = 'http://localhost:8000'
php artisan demo:seed --database-directory=storage/app/demo-platform
```

Laravel reads `DB_URL='(null)'` as null, overriding a connection URL in `.env`.
`DB_DATABASE=:memory:` is only a process mode marker. The
command writes exclusively to `--database-directory`. `TENANCY_TEMPLATE_CONNECTION`
is set explicitly to SQLite before the seeder touches any connection. `APP_URL`
should be the origin and port you intend to serve (for example
`http://localhost:8000`); seeding does not send mail or call it.

The command prompts for the demo password when `DATN_DEMO_PASSWORD` is absent.
For non-interactive runs, set it for the process only:

```powershell
$env:DATN_DEMO_PASSWORD = '<choose-a-local-demo-password>'
php artisan demo:seed
```

The default directory is `storage/app/demo-platform`. Pass `--database-directory`
to use another local directory. The directory is created when missing.

### Rerun, collisions and partial retries

The command is idempotent: rerunning it only adds missing rows and missing
domains. It never updates passwords, names, membership roles or existing fixture
values. When a deterministic demo identity already exists with a different
identity (for example the same email with a different name, the same tenant id
without the demo marker, or the same domain assigned to another tenant), the
command stops with a collision error instead of modifying the row.

If a run stops after central transports were created — for example because a
tenant scenario failed — the central database, tenant databases and domains are
kept. Fix the cause and rerun the same command and directory; it continues from
the remaining fixtures.

Directories created before `.datn-demo-platform.json` was introduced are treated
as unmarked. Choose a new directory, or delete the old demo directory explicitly
if you intend to discard it.

### Browse the demo locally

The seeder writes an isolated database set; it does not change the normal
application configuration. To run the app against the demo, point the process at
the demo central file and keep tenancy on the same SQLite template:

```powershell
$env:APP_ENV = 'local'
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = 'C:/absolute/path/to/backend/storage/app/demo-platform/central.sqlite'
$env:DB_URL = '(null)'
$env:TENANCY_TEMPLATE_CONNECTION = 'sqlite'
$env:TENANCY_ROOT_DOMAIN = 'localhost'
$env:TENANCY_PLATFORM_DOMAIN = 'platform.localhost'
$env:APP_URL = 'http://localhost:8000'
$env:MAIL_MAILER = 'log'
$env:QUEUE_CONNECTION = 'sync'
php artisan serve --host=127.0.0.1 --port=8000
```

`TENANCY_TEMPLATE_CONNECTION=sqlite` is required when the normal `.env` points
the tenant template at PostgreSQL. Each tenant row stores its own
`tenancy_db_name`, so the tenant databases are resolved from the demo directory
without changing `TENANCY_PREFIX`. `APP_URL` must use the same origin and port
that the browser and frontend use for the API. If the demo was seeded with a
different `TENANCY_ROOT_DOMAIN`, reseed with the domain you intend to serve;
domains are not rewritten by reruns.

Open the local Laravel log to read the demo customer's OTP. The log mailer
records messages locally for the reserved demo email addresses.

### Start the browser frontend

Run the Next.js app against the same backend origin and storefront hosts:

```powershell
cd ../frontend
$env:NEXT_PUBLIC_API_BASE_URL = 'http://localhost:8000/api'
$env:BACKEND_API_URL = 'http://127.0.0.1:8000/api'
npm run dev
```

Open the merchant admin on `http://localhost:3000` and the storefronts on
`http://bep-nha.localhost:3000` and `http://goc-so.localhost:3000` (or the
frontend port you chose). The browser sends the storefront hostname to the API
through `X-Tenant-Host`; keep the API origin and `APP_URL` port consistent.

### Inspect and clean up

```powershell
# File layout
Get-ChildItem storage/app/demo-platform

# Read-only inspection with the SQLite CLI (if installed)
sqlite3 storage/app/demo-platform/central.sqlite "select id, status from tenants;"

# Remove the demo only when you explicitly want to discard it
Remove-Item -Recurse -Force storage/app/demo-platform
```

The command itself never removes the directory.

## Platform fixtures

Central fixtures are created by `Database\Seeders\FullDemoPlatformSeeder`.
Everything is deterministic and uses reserved `example.invalid` email addresses.

| Area | Fixture |
|---|---|
| Tenants | `bep-nha` (Bếp Nhà), `goc-so` (Góc Số), both `active` |
| Domains | `bep-nha.localhost`, `goc-so.localhost` |
| Plans | `demo-starter`, `demo-growth`, `demo-scale` |
| Subscriptions | Bếp Nhà: `active`; Góc Số: `trialing`; no-shop merchant: `trialing` with no tenant |
| Platform invoices | Bếp Nhà `paid` + `pending`; Góc Số `failed` + `pending` |
| Super Admin | `superadmin@demo.example.invalid` |
| Owners | `owner.bep-nha@…`, `owner.goc-so@…` |
| Admins | `admin.bep-nha@…`, `admin.goc-so@…` |
| Permission-group staff | `catalog.bep-nha@…` (catalog group), `orders.goc-so@…` (orders group) |
| Cross-shop merchant | `multi.shop@…` — `owner` of Bếp Nhà, `admin` of Góc Số |
| Merchant without a shop | `no.shop@…` — no `user_tenants` row |
| Staff invitations | `pending.staff.bep-nha@…` (outstanding), `revoked.staff.goc-so@…` (revoked) |
| Customer accounts | 24 central `customer_accounts`, 12 per shop, `<customer-slug>@example.invalid` |

Practical fixture counts:

- Central: 2 tenants, 2 domains, 3 plans, 9 users, 8 memberships, 2 invitations,
  3 subscriptions, 4 platform invoices, 24 customer accounts.
- Per shop: 20 demo catalog products (plus the normal sample product), 2
  locations, 12 customers, 60 orders, 6 reviews, 3 promo codes, 2 returns, 2
  carts and 1 checkout quote. Inventory, COD and sandbox evidence follow the
  seeded orders.

The platform admin UI is the Next.js Super Admin portal on
`TENANCY_PLATFORM_DOMAIN` (default `platform.localhost`), backed by the
`/api/superadmin/*` API. The legacy Filament panel has been retired. Its
screens are the dashboard, tenants list, plans list, platform invoices list,
users list and apps list. App management uses `/api/superadmin/apps`; provider
credentials are write-only and are not seeded or exposed.

### Login matrix (placeholders only)

Use `<DATN_DEMO_PASSWORD>` for every row. No password is stored in this file or
in the source code.

| Identity | Workspace | Expected scope |
|---|---|---|
| `superadmin@demo.example.invalid` | Super Admin portal (platform host) | Super Admin: dashboard, tenants, plans, platform invoices, users, apps |
| `owner.bep-nha@demo.example.invalid` | Merchant admin | Owner of Bếp Nhà; wildcard tenant permissions |
| `owner.goc-so@demo.example.invalid` | Merchant admin | Owner of Góc Số; wildcard tenant permissions |
| `admin.bep-nha@demo.example.invalid` | Merchant admin | Admin of Bếp Nhà; wildcard tenant permissions |
| `admin.goc-so@demo.example.invalid` | Merchant admin | Admin of Góc Số; wildcard tenant permissions |
| `catalog.bep-nha@demo.example.invalid` | Merchant admin | Staff with the catalog permission group only (products, categories, media) |
| `orders.goc-so@demo.example.invalid` | Merchant admin | Staff with orders and fulfillment permission group only |
| `multi.shop@demo.example.invalid` | Merchant admin | Two memberships: owner of Bếp Nhà, admin of Góc Số |
| `no.shop@demo.example.invalid` | Merchant auth | Merchant with an active trial and no shop membership |
| `tran-ngoc-han@example.invalid` | Storefront `http://bep-nha.localhost` | Customer sign-in by real email OTP |
| `nguyen-hai-dang@example.invalid` | Storefront `http://goc-so.localhost` | Customer sign-in by real email OTP |

## Tenant scenario contract

The platform seeder does not invent tenant business data. For each tenant it
initializes tenancy and calls:

```php
app(Database\Seeders\FullDemoTenantSeeder::class)
    ->seedProfile(string $profile, array $customerAccountIds): array
```

- `$profile` is `bep-nha` or `goc-so`.
- `$customerAccountIds` maps each profile customer's ASCII slug from
  `database/seeders/data/demo-scenarios.json` to the central
  `customer_accounts.id` that was created for that customer.
- The method runs inside the initialized tenant context. It is expected to seed
  tenant locations, tenant `customers` rows linked by `customer_account_id`,
  reviews, promos and catalog data idempotently, and to return a summary array.
- The platform seeder validates the scenario file before creating anything:
  each root profile must have `shop_name`, `tagline`, exactly two `locations`,
  exactly twelve customers (`name`, ASCII `slug`, `city`), exactly six
  `reviews`, and exactly three promos (`code`, `name`, integer `percent` from 1
  to 100).

The tenant catalog is seeded through `DemoCatalogSeeder`; its source is
`database/seeders/data/demo-catalog.json`. The separate
`php artisan demo-catalog:seed {tenant} {profile}` command remains the
catalog-only entry point when the application is pointed at the target central
database.

### Dependency status

`Database\Seeders\FullDemoTenantSeeder` owns the tenant business scenario. If it
is unavailable, `demo:seed` still provisions the central platform and both tenant
databases, then exits with a clear dependency error. Rerun the same command after
the seeder is restored; the central and tenant fixtures are reused.

## Supported demo features and external actions

The demo is designed to exercise the existing platform and tenant features with
local data only:

- Platform: tenant list/status, plans, subscriptions, platform invoices,
  Super Admin dashboard MRR/tenant counts, users.
- Merchant: owners/admins/staff memberships, permission groups, pending and
  revoked staff invitations.
- Storefront: two distinct tenant domains, enabled shops, site pages seeded by
  the normal tenant provisioning pipeline, and customer accounts usable with the
  real passwordless OTP flow.
- Tenant business data is supplied by `FullDemoTenantSeeder`. Each shop gets 20
  catalog products, two locations with inventory, 12 linked tenant customers, 60
  historical orders, COD collection/remittance evidence, sandbox Bank Hub
  evidence, discounts and redemptions, fulfillments, invoices, two returns,
  reviews, carts, a checkout quote and a home page with separate draft and
  published content. The platform dashboard GMV therefore has real tenant order
  rows to aggregate.

No real external action is performed by `demo:seed`:

- No SMTP, mail provider, webhook, SePay or other payment-provider call.
- Staff invitations are stored without sending mail.
- Platform invoices use `payment_method = simulated` and placeholder transaction
  identifiers; no gateway is contacted.
- Customer OTP verification is tested with the framework `array` mailer and the
  real `POST /api/customer/otp/request` / `verify` path. There is no OTP bypass
  and no log-only shortcut.

### Catalog sources and assets

- `database/seeders/data/demo-scenarios.json` — platform scenario input (shop
  names, taglines, locations, customers, reviews, promos). It is owned by the
  data worker; the platform seeder only validates and consumes it.
- `database/seeders/data/demo-catalog.json` — catalog input for
  `DemoCatalogSeeder` (20 rows per profile).
- `public/demo-media/bep-nha.png` and `public/demo-media/goc-so.png` — actual
  local banner imagery used by the demo storefronts. The tenant scenario
  currently reuses each banner as the representative product and review
  thumbnail; the tenant worker is replacing that shared thumbnail with
  per-product representative images. No external upload is performed. If a file
  is missing, the storefront uses its normal image fallback.
- The normal sample-store seeder also creates one sample product whose media URL
  is an external Unsplash placeholder; only the browser may fetch it, and the
  seeder never uploads media.

## Known limitations

- The isolated provisioner is SQLite-only. PostgreSQL demo provisioning is not
  implemented.
- If the dependent tenant seeder is absent, a run stops after central/tenant
  provisioning and must be retried.
- Reruns do not rotate the password hashes of existing demo users or customer
  accounts. Use the password chosen on the first run.
- The platform seeder does not create tenant orders, payments or reviews by
  itself; those arrive through `FullDemoTenantSeeder`.
- The tenant scenario persists sandbox Bank Hub evidence with
  `is_sandbox = true`; it does not call a provider or receive a real IPN.
- No checkout idempotency history, refund event, real courier tracking or
  per-product media is seeded. Fulfillment references and tracking numbers are
  demo values.
- There is no destructive reset command. Delete the dedicated directory only
  when you explicitly want to discard the demo.
