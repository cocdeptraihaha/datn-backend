# API tunnel scripts

Trusted entry point for `.github/workflows/api-tunnel.yml`. The workflow only
runs manually from `main`, uses the shared `deploy-backend` concurrency group, and
verifies the deployed backend checkout is clean `main` at the workflow commit.

| Operation | Effect |
|---|---|
| `status` | Read-only aggregate state only: unit/service/autostart/user, binary integrity, token file metadata, managed config/ingress state, nginx state, process presence, and loopback preflight status codes for `/up` and the API route. |
| `install` | Preflight-gated install of the dedicated `datn-api-tunnel` systemd service, pinned `cloudflared` binary, protected managed `config.yml`, and token. Token arrives only on this operation via the workflow's `API_TUNNEL_TOKEN` action env and is written directly to a `0600` token file. |
| `stop` | Stops and disables only the managed `datn-api-tunnel` service. Managed files are kept. |

## Local-managed tunnel contract

The tunnel is locally managed (created on Cloudflare with the Cloudflare CLI),
not remotely configured. `tunnel run --token-file` alone does not route traffic;
the managed config supplies explicit ingress and is passed with `--config`:

- Hostname: `api.tenantify.id.vn`
- Service: `http://127.0.0.1:80` (Nginx main listener)
- Catch-all: `http_status:404`
- No path restriction: the whole API hostname is routed to Nginx
- Config path: `/etc/datn-api-tunnel/config.yml`, owner `datn-api-tunnel`, mode `0600`
- Unit command: `cloudflared tunnel --no-autoupdate --config /etc/datn-api-tunnel/config.yml run --token-file /etc/datn-api-tunnel/token`

## Safety boundaries

- `install` fails closed unless the local Nginx service is active and the loopback
  endpoint answers `200`: `curl --ipv4 --noproxy '*' -H 'Host: api.tenantify.id.vn' http://127.0.0.1/up`.
- Preflight also requires the API route through the same host to answer `422` for an
  empty login payload: `curl --ipv4 --noproxy '*' -H 'Host: api.tenantify.id.vn' -H 'Content-Type: application/json' -H 'Accept: application/json' --data '{}' http://127.0.0.1/api/auth/login`.
  `422` proves `api.tenantify.id.vn` reaches the Laravel API route instead of a 404 host rejection.
- `status` reports both `loopback_api_status` and `loopback_api_login_status` and marks
  `loopback_preflight=ok` only when Nginx is active, `/up` is `200`, and login is `422`.
- There is no port input; the upstream target is fixed at `http://127.0.0.1:80`.
- Existing managed config is reused only when its content, ownership, and `0600`
  mode exactly match; unexpected content or files abort the run.
- Dedicated paths only: unit `/etc/systemd/system/datn-api-tunnel.service`,
  binary `/opt/datn-api-tunnel/cloudflared`, token and config under
  `/etc/datn-api-tunnel/`. Existing unexpected files, unit contents, ownership,
  or checksums abort the run.
- Downloads only
  `github.com/cloudflare/cloudflared/releases/download/2026.12.2/cloudflared-linux-<arch>`
  for amd64 or arm64 and verifies the pinned SHA-256 before install.
- The service runs as the unprivileged `datn-api-tunnel` system user with a
  nologin shell and systemd isolation. It uses `run --token-file`; the token is
  never echoed or printed.
- The workflow requires the repository secret `API_TUNNEL_TOKEN` for `install`
  only; `status` and `stop` do not receive the token.
- No DNS, nginx, or `.env` writes; existing cloudflared services and binaries are
  untouched. Status prints aggregate flags only and never logs token contents.
