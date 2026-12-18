# IPN tunnel scripts

Trusted entry point for `.github/workflows/payment-tunnel.yml`. The workflow only
runs manually from `main`, uses the shared `deploy-backend` concurrency group, and
verifies the deployed backend checkout is clean `main` at the workflow commit.

| Operation | Effect |
|---|---|
| `status` | Read-only aggregate state only: unit/service/autostart/user, binary integrity, token file metadata, managed config/ingress state, process presence, and loopback preflight status codes. |
| `install` | Preflight-gated install of the dedicated `datn-ipn-sandbox` systemd service, pinned `cloudflared` binary, protected managed `config.yml`, and token. Token arrives only on this operation via the workflow's `IPN_TUNNEL_TOKEN` action env and is written directly to a `0600` token file. |
| `stop` | Stops and disables only the managed `datn-ipn-sandbox` service. Managed files are kept. |

## Local-managed tunnel contract

The tunnel is locally managed (created with the Cloudflare CLI), not remotely
configured. `tunnel run --token-file` alone does not route traffic; the managed
config supplies explicit ingress and is passed with `--config`:

- Hostname: `ipn-sandbox.tenantify.id.vn`
- Path: `^/api/webhooks/sepay-bank-hub$`
- Service: `http://127.0.0.1:18081` (dedicated nginx loopback listener)
- Catch-all: `http_status:404`
- Config path: `/etc/datn-ipn-sandbox/config.yml`, owner `datn-ipn-sandbox`, mode `0600`
- Unit command: `cloudflared tunnel --no-autoupdate --config /etc/datn-ipn-sandbox/config.yml run --token-file /etc/datn-ipn-sandbox/token`

## Safety boundaries

- Loopback listener port comes from the numeric `ipn_listen_port` input (default
  `18081`, repository variable fallback) and must be in `1024..65535`.
- `install` fails closed unless the separate nginx loopback listener answers:
  non-IPN path `404`, wrong method on `/api/webhooks/sepay-bank-hub` `405`, and
  unauthenticated POST to that path `401`.
- Existing managed config is reused only when its content, ownership, and `0600`
  mode exactly match; unexpected content or files abort the run.
- Dedicated paths only: unit `/etc/systemd/system/datn-ipn-sandbox.service`,
  binary `/opt/datn-ipn-sandbox/cloudflared`, token and config under
  `/etc/datn-ipn-sandbox/`. Existing unexpected files, unit contents, ownership,
  or checksums abort the run.
- Downloads only
  `github.com/cloudflare/cloudflared/releases/download/2026.12.2/cloudflared-linux-<arch>`
  for amd64 or arm64 and verifies the pinned SHA-256 before install.
- The service runs as the unprivileged `datn-ipn-sandbox` system user with a
  nologin shell and systemd isolation. It uses `run --token-file`; the token is
  never echoed or printed.
- No DNS, nginx, or `.env` writes; existing cloudflared services and binaries are
  untouched. Status prints aggregate flags only and never logs token contents.
