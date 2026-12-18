# Payment sandbox operations scripts

Trusted entry point for `.github/workflows/payment-sandbox.yml`. The workflow only
runs after verifying the deployed backend checkout is clean `main` at the same
commit as the workflow run, from a manual `workflow_dispatch` on `main`.

| Operation | Effect |
|---|---|
| `status` | Read-only and the default: Laravel boot, effective Bank Hub and simulation flags, central/QA-tenant migration and table readiness, route readiness, local QA availability probe with `Host: nep-nha-qa17.localhost`, local invalid-auth IPN probe expected `401`, nginx TLS listener, existing `cloudflared`, existing scheduler cron/systemd presence, managed IPN listener state, and expiry command/timer state. Booleans only. |
| `ipn-setup` | Installs or verifies the managed loopback Nginx listener (`127.0.0.1:18081`) that only proxies exact `POST /api/webhooks/sepay-bank-hub` to `127.0.0.1:80` with `Host: localhost`, preserving `Authorization` and the request body. Other paths return `404`, other methods on the path return `405` (verified with `GET /`, `GET` on the IPN path, and `POST` on a sibling path). Conflicting ports or unmanaged files abort; `nginx -t` failure rolls back; reloads only nginx. Does not configure Cloudflare. |
| `ipn-remove` | Removes only the managed listener and enabled symlink, with `nginx -t` and reload rollback. Missing files are a no-op; unmanaged files are never removed. |
| `timer-install` | Idempotently installs `/etc/cron.d/datn-payment-expiry` to run only the single verified expiry command (`payments:expire-bank-hub`) every minute as `www-data`. No parameters are accepted from the workflow; the fixed command must exist in `artisan list --raw`. Existing unmanaged files abort. |
| `timer-remove` | Idempotently removes only the managed timer file after verifying its exact managed shape. Never touches the existing `schedule:run` scheduler or other cron entries. |

Safety rules: no `.env` writes, no live IPN transaction (the invalid-auth probe is
rejected before validation), no secrets or account identifiers in output, no
other services modified, no untrusted parameters, and no VPS actions are taken
until an operator manually dispatches the workflow on `main`. The workflow shares
the `deploy-backend` concurrency group and the same deployment SSH
credentials/port and checkout guards as `search-operations.yml`.
