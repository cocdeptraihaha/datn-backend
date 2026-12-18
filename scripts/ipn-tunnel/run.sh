#!/usr/bin/env bash
set -euo pipefail
IFS=$'\n\t'

OPERATION="${1:-}"
APP_ROOT="$(pwd -P)"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"

SERVICE_NAME="datn-ipn-sandbox"
SERVICE_USER="datn-ipn-sandbox"
SERVICE_GROUP="datn-ipn-sandbox"
UNIT_PATH="/etc/systemd/system/${SERVICE_NAME}.service"
BIN_DIR="/opt/datn-ipn-sandbox"
BIN_PATH="${BIN_DIR}/cloudflared"
TOKEN_DIR="/etc/datn-ipn-sandbox"
TOKEN_PATH="${TOKEN_DIR}/token"
CONFIG_PATH="${TOKEN_DIR}/config.yml"
IPN_HOSTNAME="ipn-sandbox.tenantify.id.vn"
IPN_PATH="/api/webhooks/sepay-bank-hub"
NON_IPN_PATH="/datn-ipn-tunnel-preflight"
CF_VERSION="2026.12.2"
CF_BASE_URL="https://github.com/cloudflare/cloudflared/releases/download/${CF_VERSION}"
SHA_AMD64="758796d8fdea3c095a6899865e50a7a80b99d12d63a6e0e881ac14dcb1da51c2"
SHA_ARM64="4dcab96c353485a9b7f3919c2762f2875560553469460c821a696b6f16e2d947"

IPN_LISTEN_PORT="${IPN_LISTEN_PORT:-18081}"
ARCH=""
ARCH_SHA=""
UNIT_EXISTS="no"
TMP_DOWNLOAD_DIR=""
TMP_BIN_FILE=""
TMP_TOKEN_FILE=""
TMP_CONFIG_FILE=""
TMP_UNIT_FILE=""

say() {
    printf '%s\n' "$*"
}

fail() {
    printf 'error=%s\n' "$*" >&2
    exit 1
}

case "$OPERATION" in
    status|install|stop) ;;
    *) fail "unsupported_operation" ;;
esac

case "$APP_ROOT" in
    /?*) ;;
    *) fail "app_root_must_be_absolute" ;;
esac
case "$APP_ROOT" in
    *[!A-Za-z0-9._/-]*) fail "app_root_unsupported_chars" ;;
esac

[ "$SCRIPT_DIR" = "$APP_ROOT/scripts/ipn-tunnel" ] || fail "untrusted_script_path"
[ "$(git -C "$APP_ROOT" rev-parse --show-toplevel 2>/dev/null || true)" = "$APP_ROOT" ] || fail "not_app_repository_root"
[ "$(git -C "$APP_ROOT" rev-parse --abbrev-ref HEAD 2>/dev/null || true)" = "main" ] || fail "checkout_not_main"

EXPECTED_SHA="${IPN_EXPECTED_SHA:-}"
case "$EXPECTED_SHA" in
    ''|*[!A-Za-z0-9]*) fail "expected_sha_missing_or_invalid" ;;
esac
if [ "${#EXPECTED_SHA}" -ne 40 ]; then
    fail "expected_sha_invalid_length"
fi
CURRENT_SHA="$(git -C "$APP_ROOT" rev-parse HEAD 2>/dev/null || true)"
[ "$CURRENT_SHA" = "$EXPECTED_SHA" ] || fail "checkout_sha_mismatch"

if [ -n "$(git -C "$APP_ROOT" status --porcelain --untracked-files=no)" ]; then
    fail "tracked_files_dirty"
fi
if [ -n "$(git -C "$APP_ROOT" status --porcelain -- scripts/ipn-tunnel)" ]; then
    fail "script_directory_dirty_or_untracked"
fi
if ! git -C "$APP_ROOT" diff --quiet HEAD -- scripts/ipn-tunnel; then
    fail "script_directory_differs_from_head"
fi

if [ ! -f "$SCRIPT_DIR/run.sh" ] || [ -L "$SCRIPT_DIR/run.sh" ]; then
    fail "trusted_script_file_missing"
fi

case "$IPN_LISTEN_PORT" in
    ''|0*|*[!0-9]*) fail "listen_port_missing_or_invalid" ;;
esac
if [ "${#IPN_LISTEN_PORT}" -lt 4 ] || [ "${#IPN_LISTEN_PORT}" -gt 5 ]; then
    fail "listen_port_out_of_range"
fi
if [ "$IPN_LISTEN_PORT" -lt 1024 ] || [ "$IPN_LISTEN_PORT" -gt 65535 ]; then
    fail "listen_port_out_of_range"
fi

is_root() {
    [ "$(id -u 2>/dev/null || echo 1)" -eq 0 ]
}

sudo_available() {
    command -v sudo >/dev/null 2>&1 && sudo -n true >/dev/null 2>&1
}

require_privileges() {
    if is_root; then
        return 0
    fi
    if sudo_available; then
        return 0
    fi
    fail "root_or_passwordless_sudo_required"
}

priv() {
    if is_root; then
        "$@"
    else
        sudo -n "$@"
    fi
}

cleanup() {
    if [ -n "$TMP_DOWNLOAD_DIR" ] && [ -d "$TMP_DOWNLOAD_DIR" ]; then
        priv rm -rf -- "$TMP_DOWNLOAD_DIR" 2>/dev/null || true
    fi
    if [ -n "$TMP_BIN_FILE" ]; then
        priv rm -f -- "$TMP_BIN_FILE" 2>/dev/null || true
    fi
    if [ -n "$TMP_TOKEN_FILE" ]; then
        priv rm -f -- "$TMP_TOKEN_FILE" 2>/dev/null || true
    fi
    if [ -n "$TMP_CONFIG_FILE" ]; then
        priv rm -f -- "$TMP_CONFIG_FILE" 2>/dev/null || true
    fi
    if [ -n "$TMP_UNIT_FILE" ]; then
        priv rm -f -- "$TMP_UNIT_FILE" 2>/dev/null || true
    fi
}

trap cleanup EXIT

path_mode_owner() {
    local path="$1"
    if is_root; then
        stat -c '%u:%g:%a' -- "$path" 2>/dev/null || true
    elif sudo_available; then
        sudo -n stat -c '%u:%g:%a' -- "$path" 2>/dev/null || true
    else
        stat -c '%u:%g:%a' -- "$path" 2>/dev/null || true
    fi
}

sha256_file() {
    local path="$1"
    if is_root; then
        sha256sum -- "$path" 2>/dev/null | awk '{print $1}'
    elif sudo_available; then
        sudo -n sha256sum -- "$path" 2>/dev/null | awk '{print $1}'
    else
        sha256sum -- "$path" 2>/dev/null | awk '{print $1}'
    fi
}

detect_arch() {
    case "$(uname -m)" in
        x86_64|amd64)
            ARCH="amd64"
            ARCH_SHA="$SHA_AMD64"
            return 0
            ;;
        aarch64|arm64)
            ARCH="arm64"
            ARCH_SHA="$SHA_ARM64"
            return 0
            ;;
        *)
            return 1
            ;;
    esac
}

http_code() {
    local code
    code="$(curl -q --ipv4 --noproxy '*' --silent --output /dev/null --write-out '%{http_code}' --connect-timeout 3 --max-time 5 "$@" 2>/dev/null || true)"
    case "$code" in
        [0-9][0-9][0-9]) printf '%s' "$code" ;;
        *) printf '000' ;;
    esac
}

probe_loopback_results() {
    if ! command -v curl >/dev/null 2>&1; then
        NON_IPN_CODE="000"
        WRONG_METHOD_CODE="000"
        UNAUTH_POST_CODE="000"
        return 0
    fi
    NON_IPN_CODE="$(http_code -H "Host: ${IPN_HOSTNAME}" "http://127.0.0.1:${IPN_LISTEN_PORT}${NON_IPN_PATH}")"
    WRONG_METHOD_CODE="$(http_code -H "Host: ${IPN_HOSTNAME}" -X GET "http://127.0.0.1:${IPN_LISTEN_PORT}${IPN_PATH}")"
    UNAUTH_POST_CODE="$(http_code -H "Host: ${IPN_HOSTNAME}" -X POST -H 'Content-Type: application/json' --data '{}' "http://127.0.0.1:${IPN_LISTEN_PORT}${IPN_PATH}")"
}

run_preflight() {
    command -v curl >/dev/null 2>&1 || fail "curl_unavailable"
    probe_loopback_results
    say "loopback_non_ipn_status=${NON_IPN_CODE}"
    say "loopback_wrong_method_status=${WRONG_METHOD_CODE}"
    say "loopback_unauth_post_status=${UNAUTH_POST_CODE}"
    [ "$NON_IPN_CODE" = "404" ] || fail "preflight_non_ipn_not_404"
    [ "$WRONG_METHOD_CODE" = "405" ] || fail "preflight_wrong_method_not_405"
    [ "$UNAUTH_POST_CODE" = "401" ] || fail "preflight_unauth_post_not_401"
    say "loopback_preflight=ok"
}

cat_file() {
    local path="$1"
    if is_root; then
        cat "$path" 2>/dev/null || true
    elif sudo_available; then
        sudo -n cat "$path" 2>/dev/null || true
    else
        cat "$path" 2>/dev/null || true
    fi
}

render_config() {
    cat <<EOF
# Managed by DATN scripts/ipn-tunnel (payment-tunnel workflow). Do not edit manually.
ingress:
  - hostname: ipn-sandbox.tenantify.id.vn
    path: ^/api/webhooks/sepay-bank-hub$
    service: http://127.0.0.1:${IPN_LISTEN_PORT}
  - service: http_status:404
EOF
}

verify_config_ingress() {
    local content last host_count catch_count

    content="$(cat_file "$CONFIG_PATH")"
    if [ -z "$content" ]; then
        fail "ingress_config_missing"
    fi

    printf '%s\n' "$content" | grep -Fxq "ingress:" || fail "ingress_config_invalid_header"
    printf '%s\n' "$content" | grep -Fxq "  - hostname: ipn-sandbox.tenantify.id.vn" || fail "ingress_config_invalid_hostname"
    printf '%s\n' "$content" | grep -Fxq '    path: ^/api/webhooks/sepay-bank-hub$' || fail "ingress_config_invalid_path"
    printf '%s\n' "$content" | grep -Fxq "    service: http://127.0.0.1:${IPN_LISTEN_PORT}" || fail "ingress_config_invalid_service"
    printf '%s\n' "$content" | grep -Fxq "  - service: http_status:404" || fail "ingress_config_invalid_catch_all"

    host_count="$(printf '%s\n' "$content" | grep -Fxc "  - hostname: ipn-sandbox.tenantify.id.vn" || true)"
    if [ "$host_count" -ne 1 ]; then
        fail "ingress_config_invalid_rule_count"
    fi
    catch_count="$(printf '%s\n' "$content" | grep -Fxc "  - service: http_status:404" || true)"
    if [ "$catch_count" -ne 1 ]; then
        fail "ingress_config_invalid_catch_all_count"
    fi

    last="$(printf '%s\n' "$content" | awk 'NF { line = $0 } END { print line }')"
    if [ "$last" != "  - service: http_status:404" ]; then
        fail "ingress_config_catch_all_not_last"
    fi

    say "ipn_tunnel_ingress=ok"
}

render_unit() {
    cat <<EOF
# Managed by DATN scripts/ipn-tunnel (payment-tunnel workflow). Do not edit manually.
[Unit]
Description=DATN restricted IPN sandbox Cloudflare Tunnel
After=network-online.target
Wants=network-online.target
ConditionPathExists=$BIN_PATH
ConditionPathExists=$TOKEN_PATH
ConditionPathExists=$CONFIG_PATH

[Service]
Type=simple
User=$SERVICE_USER
Group=$SERVICE_GROUP
ExecStart=$BIN_PATH tunnel --no-autoupdate --config $CONFIG_PATH run --token-file $TOKEN_PATH
Restart=always
RestartSec=5
NoNewPrivileges=true
PrivateTmp=true
PrivateDevices=true
ProtectSystem=strict
ProtectHome=true
ProtectKernelTunables=true
ProtectKernelModules=true
ProtectControlGroups=true
ProtectKernelLogs=true
RestrictAddressFamilies=AF_INET AF_INET6 AF_NETLINK AF_UNIX
RestrictNamespaces=true
RestrictRealtime=true
RestrictSUIDSGID=true
LockPersonality=true
MemoryDenyWriteExecute=true
SystemCallArchitectures=native
CapabilityBoundingSet=
AmbientCapabilities=
StateDirectory=datn-ipn-sandbox
StateDirectoryMode=0700
UMask=0077
LimitNOFILE=4096

[Install]
WantedBy=multi-user.target
EOF
}

read_unit_file() {
    cat_file "$UNIT_PATH"
}

read_config_file() {
    cat_file "$CONFIG_PATH"
}

unit_state() {
    local expected existing

    if [ -e "$UNIT_PATH" ] || [ -L "$UNIT_PATH" ]; then
        if [ -f "$UNIT_PATH" ] && [ ! -L "$UNIT_PATH" ]; then
            expected="$(render_unit)"
            existing="$(read_unit_file)"
            if [ -n "$existing" ] && [ "$existing" = "$expected" ]; then
                printf 'managed'
                return 0
            fi
        fi
        printf 'unmanaged'
        return 0
    fi
    printf 'missing'
}

service_check_safety() {
    local expected existing alt fragment

    expected="$(render_unit)"

    for alt in "/lib/systemd/system/${SERVICE_NAME}.service" "/usr/lib/systemd/system/${SERVICE_NAME}.service"; do
        if [ -e "$alt" ] || [ -L "$alt" ]; then
            fail "conflicting_unit_path"
        fi
    done

    if [ -e "$UNIT_PATH" ] || [ -L "$UNIT_PATH" ]; then
        if [ ! -f "$UNIT_PATH" ] || [ -L "$UNIT_PATH" ]; then
            fail "existing_unit_path_invalid"
        fi
        if ! command -v systemctl >/dev/null 2>&1; then
            fail "systemctl_unavailable"
        fi
        existing="$(read_unit_file)"
        if [ -z "$existing" ] || [ "$existing" != "$expected" ]; then
            fail "existing_unit_differs_refusing_overwrite"
        fi
        UNIT_EXISTS="yes"
    else
        UNIT_EXISTS="no"
    fi

    if command -v systemctl >/dev/null 2>&1; then
        fragment="$(systemctl show -p FragmentPath --value "$SERVICE_NAME" 2>/dev/null || true)"
        if [ -n "$fragment" ] && [ "$fragment" != "$UNIT_PATH" ]; then
            fail "service_loaded_from_untrusted_path"
        fi
    fi
}

validate_token_env() {
    local token="${IPN_TUNNEL_TOKEN:-}"

    case "$token" in
        ''|*[[:space:]]*) fail "tunnel_token_missing_or_invalid" ;;
    esac
    if [ "${#token}" -lt 20 ]; then
        fail "tunnel_token_missing_or_invalid"
    fi
}

check_existing_user() {
    local passwd shell home uid gid group_name

    if id "$SERVICE_USER" >/dev/null 2>&1; then
        passwd="$(getent passwd "$SERVICE_USER" 2>/dev/null | head -n 1)"
        shell="$(printf '%s\n' "$passwd" | awk -F: '{print $7}')"
        home="$(printf '%s\n' "$passwd" | awk -F: '{print $6}')"
        uid="$(id -u "$SERVICE_USER")"
        gid="$(id -g "$SERVICE_USER")"

        if [ "$uid" -eq 0 ]; then
            fail "existing_service_user_unmanaged"
        fi
        case "$shell" in
            */nologin|*/false) ;;
            *) fail "existing_service_user_unmanaged" ;;
        esac
        case "$home" in
            /nonexistent|/var/lib/"$SERVICE_USER") ;;
            *) fail "existing_service_user_unmanaged" ;;
        esac
        group_name="$(getent group "$gid" 2>/dev/null | awk -F: '{print $1}')"
        if [ "$group_name" != "$SERVICE_GROUP" ]; then
            fail "existing_service_group_unmanaged"
        fi
        return 0
    fi

    if getent group "$SERVICE_GROUP" >/dev/null 2>&1; then
        fail "existing_service_group_unmanaged"
    fi
}

create_service_user() {
    local useradd_bin nologin

    if id "$SERVICE_USER" >/dev/null 2>&1; then
        return 0
    fi

    useradd_bin="$(command -v useradd 2>/dev/null || true)"
    if [ -z "$useradd_bin" ] && [ -x /usr/sbin/useradd ]; then
        useradd_bin="/usr/sbin/useradd"
    fi
    if [ -z "$useradd_bin" ]; then
        fail "useradd_unavailable"
    fi

    nologin="/usr/sbin/nologin"
    if [ ! -x "$nologin" ]; then
        nologin="/sbin/nologin"
    fi
    if [ ! -x "$nologin" ]; then
        fail "nologin_shell_unavailable"
    fi

    if ! priv "$useradd_bin" --system --no-create-home --home-dir /nonexistent --shell "$nologin" --user-group "$SERVICE_USER" >/dev/null 2>&1; then
        fail "service_user_create_failed"
    fi
    say "ipn_tunnel_user=created"
}

check_existing_state() {
    local entries entry meta uid gid actual expected

    if [ -e "$BIN_DIR" ] || [ -L "$BIN_DIR" ]; then
        if [ ! -d "$BIN_DIR" ] || [ -L "$BIN_DIR" ]; then
            fail "existing_binary_dir_unmanaged"
        fi
        meta="$(path_mode_owner "$BIN_DIR")"
        if [ "$meta" != "0:0:755" ]; then
            fail "existing_binary_dir_unmanaged"
        fi
        entries="$(priv ls -A -- "$BIN_DIR" 2>/dev/null || true)"
        case "$entries" in
            ''|cloudflared) ;;
            *) fail "existing_binary_dir_unmanaged" ;;
        esac
    fi

    if [ -e "$TOKEN_DIR" ] || [ -L "$TOKEN_DIR" ]; then
        if [ ! -d "$TOKEN_DIR" ] || [ -L "$TOKEN_DIR" ]; then
            fail "existing_token_dir_unmanaged"
        fi
        meta="$(path_mode_owner "$TOKEN_DIR")"
        if [ "$meta" != "0:0:755" ]; then
            fail "existing_token_dir_unmanaged"
        fi
        entries="$(priv ls -A -- "$TOKEN_DIR" 2>/dev/null || true)"
        if [ -n "$entries" ]; then
            while IFS= read -r entry; do
                case "$entry" in
                    ''|token|config.yml) ;;
                    *) fail "existing_token_dir_unmanaged" ;;
                esac
            done <<< "$entries"
        fi
    fi

    if [ -e "$BIN_PATH" ] || [ -L "$BIN_PATH" ]; then
        if [ ! -f "$BIN_PATH" ] || [ -L "$BIN_PATH" ]; then
            fail "existing_binary_unmanaged"
        fi
        meta="$(path_mode_owner "$BIN_PATH")"
        if [ "$meta" != "0:0:755" ]; then
            fail "existing_binary_unmanaged"
        fi
        actual="$(sha256_file "$BIN_PATH" || true)"
        if [ "$actual" != "$ARCH_SHA" ]; then
            fail "existing_binary_hash_mismatch"
        fi
    fi

    if [ -e "$TOKEN_PATH" ] || [ -L "$TOKEN_PATH" ]; then
        if [ ! -f "$TOKEN_PATH" ] || [ -L "$TOKEN_PATH" ]; then
            fail "existing_token_file_unmanaged"
        fi
        uid="$(id -u "$SERVICE_USER" 2>/dev/null || true)"
        gid="$(id -g "$SERVICE_USER" 2>/dev/null || true)"
        if [ -z "$uid" ] || [ -z "$gid" ]; then
            fail "existing_token_file_unmanaged"
        fi
        meta="$(path_mode_owner "$TOKEN_PATH")"
        if [ "$meta" != "${uid}:${gid}:600" ]; then
            fail "existing_token_file_unmanaged"
        fi
    fi

    if [ -e "$CONFIG_PATH" ] || [ -L "$CONFIG_PATH" ]; then
        if [ ! -f "$CONFIG_PATH" ] || [ -L "$CONFIG_PATH" ]; then
            fail "existing_config_file_unmanaged"
        fi
        uid="$(id -u "$SERVICE_USER" 2>/dev/null || true)"
        gid="$(id -g "$SERVICE_USER" 2>/dev/null || true)"
        if [ -z "$uid" ] || [ -z "$gid" ]; then
            fail "existing_config_file_unmanaged"
        fi
        meta="$(path_mode_owner "$CONFIG_PATH")"
        if [ "$meta" != "${uid}:${gid}:600" ]; then
            fail "existing_config_file_unmanaged"
        fi
        expected="$(render_config)"
        actual="$(read_config_file)"
        if [ "$actual" != "$expected" ]; then
            fail "existing_config_differs_refusing_overwrite"
        fi
    fi
}

ensure_dirs() {
    if [ ! -e "$BIN_DIR" ]; then
        if ! priv install -d -o root -g root -m 0755 "$BIN_DIR"; then
            fail "binary_dir_create_failed"
        fi
    fi
    if [ ! -e "$TOKEN_DIR" ]; then
        if ! priv install -d -o root -g root -m 0755 "$TOKEN_DIR"; then
            fail "token_dir_create_failed"
        fi
    fi
}

install_binary() {
    local dl url actual

    if [ -f "$BIN_PATH" ] && [ ! -L "$BIN_PATH" ]; then
        say "cloudflared_binary=managed"
        return 0
    fi

    command -v curl >/dev/null 2>&1 || fail "curl_unavailable"
    command -v sha256sum >/dev/null 2>&1 || fail "sha256sum_unavailable"

    TMP_DOWNLOAD_DIR="$(priv mktemp -d /tmp/datn-ipn-sandbox.XXXXXX)" || fail "temp_dir_create_failed"
    dl="${TMP_DOWNLOAD_DIR}/cloudflared"
    url="${CF_BASE_URL}/cloudflared-linux-${ARCH}"

    if ! priv curl -q --proto '=https' --proto-redir '=https' --tlsv1.2 --location --fail --silent --show-error --retry 2 --connect-timeout 10 --max-time 180 --output "$dl" "$url"; then
        fail "cloudflared_download_failed"
    fi

    actual="$(sha256_file "$dl" || true)"
    if [ "$actual" != "$ARCH_SHA" ]; then
        fail "cloudflared_checksum_mismatch"
    fi

    TMP_BIN_FILE="${BIN_DIR}/.cloudflared.tmp.$$"
    if ! priv install -o root -g root -m 0755 "$dl" "$TMP_BIN_FILE"; then
        fail "binary_install_failed"
    fi
    if ! priv mv -f -- "$TMP_BIN_FILE" "$BIN_PATH"; then
        fail "binary_install_failed"
    fi
    TMP_BIN_FILE=""

    if ! priv rm -rf -- "$TMP_DOWNLOAD_DIR"; then
        fail "temp_dir_cleanup_failed"
    fi
    TMP_DOWNLOAD_DIR=""

    say "cloudflared_binary=installed"
}

install_token_file() {
    local token="${IPN_TUNNEL_TOKEN:-}" uid gid

    validate_token_env
    uid="$(id -u "$SERVICE_USER" 2>/dev/null || true)"
    gid="$(id -g "$SERVICE_USER" 2>/dev/null || true)"
    if [ -z "$uid" ] || [ -z "$gid" ]; then
        fail "service_user_missing"
    fi

    TMP_TOKEN_FILE="${TOKEN_DIR}/.token.tmp.$$"
    if ! printf '%s' "$token" | priv sh -c 'umask 077; cat > "$1"' _ "$TMP_TOKEN_FILE"; then
        fail "token_write_failed"
    fi
    if ! priv chown "${uid}:${gid}" -- "$TMP_TOKEN_FILE"; then
        fail "token_chown_failed"
    fi
    if ! priv chmod 0600 -- "$TMP_TOKEN_FILE"; then
        fail "token_chmod_failed"
    fi
    if ! priv mv -f -- "$TMP_TOKEN_FILE" "$TOKEN_PATH"; then
        fail "token_install_failed"
    fi
    TMP_TOKEN_FILE=""
    say "ipn_tunnel_token_file=managed"
}

install_config() {
    local expected existing uid gid

    expected="$(render_config)"

    if [ -e "$CONFIG_PATH" ] || [ -L "$CONFIG_PATH" ]; then
        if [ ! -f "$CONFIG_PATH" ] || [ -L "$CONFIG_PATH" ]; then
            fail "existing_config_file_unmanaged"
        fi
        existing="$(read_config_file)"
        if [ "$existing" != "$expected" ]; then
            fail "existing_config_differs_refusing_overwrite"
        fi
        verify_config_ingress
        say "ipn_tunnel_config=managed"
        return 0
    fi

    uid="$(id -u "$SERVICE_USER" 2>/dev/null || true)"
    gid="$(id -g "$SERVICE_USER" 2>/dev/null || true)"
    if [ -z "$uid" ] || [ -z "$gid" ]; then
        fail "service_user_missing"
    fi

    TMP_CONFIG_FILE="${TOKEN_DIR}/.config.tmp.$$"
    if ! printf '%s\n' "$expected" | priv sh -c 'umask 077; cat > "$1"' _ "$TMP_CONFIG_FILE"; then
        fail "config_write_failed"
    fi
    if ! priv chown "${uid}:${gid}" -- "$TMP_CONFIG_FILE"; then
        fail "config_chown_failed"
    fi
    if ! priv chmod 0600 -- "$TMP_CONFIG_FILE"; then
        fail "config_chmod_failed"
    fi
    if ! priv mv -f -- "$TMP_CONFIG_FILE" "$CONFIG_PATH"; then
        fail "config_install_failed"
    fi
    TMP_CONFIG_FILE=""

    verify_config_ingress
    say "ipn_tunnel_config=installed"
}

validate_cloudflared_ingress() {
    if is_root; then
        command -v runuser >/dev/null 2>&1 || fail "runuser_unavailable"
        if ! runuser -u "$SERVICE_USER" -- "$BIN_PATH" tunnel --config "$CONFIG_PATH" ingress validate >/dev/null 2>&1; then
            fail "cloudflared_ingress_validate_failed"
        fi
    else
        if ! sudo -n -u "$SERVICE_USER" -- "$BIN_PATH" tunnel --config "$CONFIG_PATH" ingress validate >/dev/null 2>&1; then
            fail "cloudflared_ingress_validate_failed"
        fi
    fi
    say "cloudflared_ingress_validate=ok"
}

install_unit() {
    local expected

    if [ "$UNIT_EXISTS" = "yes" ]; then
        say "ipn_tunnel_unit=managed"
        return 0
    fi

    expected="$(render_unit)"
    TMP_UNIT_FILE="/etc/systemd/system/.${SERVICE_NAME}.service.tmp.$$"

    if ! printf '%s\n' "$expected" | priv tee "$TMP_UNIT_FILE" >/dev/null; then
        fail "unit_write_failed"
    fi
    if ! priv chown root:root -- "$TMP_UNIT_FILE"; then
        fail "unit_chown_failed"
    fi
    if ! priv chmod 0644 -- "$TMP_UNIT_FILE"; then
        fail "unit_chmod_failed"
    fi
    if ! priv mv -f -- "$TMP_UNIT_FILE" "$UNIT_PATH"; then
        fail "unit_install_failed"
    fi
    TMP_UNIT_FILE=""
    UNIT_EXISTS="yes"
    say "ipn_tunnel_unit=installed"
}

start_service() {
    local attempt count

    command -v systemctl >/dev/null 2>&1 || fail "systemctl_unavailable"
    priv systemctl daemon-reload || fail "systemd_daemon_reload_failed"
    priv systemctl enable "$SERVICE_NAME" >/dev/null 2>&1 || fail "service_enable_failed"
    priv systemctl restart "$SERVICE_NAME" || fail "service_restart_failed"

    attempt=0
    while [ "$attempt" -lt 10 ]; do
        if systemctl is-active --quiet "$SERVICE_NAME"; then
            if ! command -v pgrep >/dev/null 2>&1; then
                break
            fi
            count="$(pgrep -u "$SERVICE_USER" -fc '[c]loudflared' 2>/dev/null || true)"
            case "$count" in
                ''|*[!0-9]*) count=0 ;;
            esac
            if [ "$count" -ge 1 ]; then
                say "ipn_tunnel_processes=present"
                return 0
            fi
        fi
        sleep 1
        attempt=$((attempt + 1))
    done

    if ! systemctl is-active --quiet "$SERVICE_NAME"; then
        fail "service_inactive_after_start"
    fi
    if command -v pgrep >/dev/null 2>&1; then
        fail "service_process_missing"
    fi
}

install_operation() {
    detect_arch || fail "unsupported_arch"
    require_privileges

    for cmd in curl sha256sum systemctl install mktemp stat; do
        command -v "$cmd" >/dev/null 2>&1 || fail "required_command_missing_${cmd}"
    done

    validate_token_env
    run_preflight
    check_existing_user
    check_existing_state
    service_check_safety

    create_service_user
    ensure_dirs
    install_binary
    install_config
    validate_cloudflared_ingress
    install_token_file
    install_unit
    start_service

    say "ipn_tunnel_unit=managed"
    say "ipn_tunnel_service=active"
    say "ipn_tunnel_autostart=enabled"
    say "cloudflared_binary=managed"
    say "cloudflared_integrity=verified"
    say "ipn_tunnel_config=managed"
    say "install=ok"
}

stop_operation() {
    local state

    require_privileges
    command -v systemctl >/dev/null 2>&1 || fail "systemctl_unavailable"

    state="$(unit_state)"
    if [ "$state" = "missing" ]; then
        say "ipn_tunnel_unit=missing"
        say "ipn_tunnel_service=missing"
        say "stop=ok"
        return 0
    fi
    if [ "$state" != "managed" ]; then
        fail "existing_unit_unmanaged_refusing_stop"
    fi

    service_check_safety

    if systemctl is-active --quiet "$SERVICE_NAME"; then
        priv systemctl stop "$SERVICE_NAME" || fail "service_stop_failed"
        say "ipn_tunnel_service=stopped"
    else
        say "ipn_tunnel_service=inactive"
    fi

    if systemctl is-enabled --quiet "$SERVICE_NAME" 2>/dev/null; then
        priv systemctl disable "$SERVICE_NAME" >/dev/null 2>&1 || fail "service_disable_failed"
        say "ipn_tunnel_autostart=disabled"
    else
        say "ipn_tunnel_autostart=unchanged"
    fi

    if systemctl is-active --quiet "$SERVICE_NAME"; then
        fail "service_still_active"
    fi
    say "stop=ok"
}

status_operation() {
    local state service_state enabled_state enabled_out user_state binary_state token_state config_state
    local uid gid meta actual expected count

    state="$(unit_state)"

    service_state="unavailable"
    enabled_state="unknown"
    if command -v systemctl >/dev/null 2>&1; then
        if systemctl is-active --quiet "$SERVICE_NAME" 2>/dev/null; then
            service_state="active"
        else
            service_state="inactive"
        fi
        enabled_out="$(systemctl is-enabled "$SERVICE_NAME" 2>/dev/null || true)"
        case "$enabled_out" in
            enabled) enabled_state="enabled" ;;
            disabled) enabled_state="disabled" ;;
            *) enabled_state="unknown" ;;
        esac
    fi

    user_state="missing"
    if id "$SERVICE_USER" >/dev/null 2>&1; then
        user_state="present"
    fi

    binary_state="unknown_arch"
    if detect_arch; then
        if [ ! -e "$BIN_PATH" ] && [ ! -L "$BIN_PATH" ]; then
            binary_state="missing"
        elif [ ! -f "$BIN_PATH" ] || [ -L "$BIN_PATH" ]; then
            binary_state="unmanaged"
        else
            meta="$(path_mode_owner "$BIN_PATH")"
            actual="$(sha256_file "$BIN_PATH" || true)"
            if [ "$meta" = "0:0:755" ] && [ "$actual" = "$ARCH_SHA" ]; then
                binary_state="managed"
            else
                binary_state="unmanaged"
            fi
        fi
    fi

    token_state="missing_user"
    if id "$SERVICE_USER" >/dev/null 2>&1; then
        if [ ! -e "$TOKEN_PATH" ] && [ ! -L "$TOKEN_PATH" ]; then
            token_state="missing"
        elif [ ! -f "$TOKEN_PATH" ] || [ -L "$TOKEN_PATH" ]; then
            token_state="unmanaged"
        else
            uid="$(id -u "$SERVICE_USER")"
            gid="$(id -g "$SERVICE_USER")"
            meta="$(path_mode_owner "$TOKEN_PATH")"
            if [ "$meta" = "${uid}:${gid}:600" ]; then
                token_state="managed"
            else
                token_state="unmanaged"
            fi
        fi
    fi

    config_state="missing_user"
    if id "$SERVICE_USER" >/dev/null 2>&1; then
        config_state="missing"
        if [ -e "$CONFIG_PATH" ] || [ -L "$CONFIG_PATH" ]; then
            if [ ! -f "$CONFIG_PATH" ] || [ -L "$CONFIG_PATH" ]; then
                config_state="unmanaged"
            else
                uid="$(id -u "$SERVICE_USER")"
                gid="$(id -g "$SERVICE_USER")"
                meta="$(path_mode_owner "$CONFIG_PATH")"
                expected="$(render_config)"
                actual="$(read_config_file)"
                if [ "$meta" = "${uid}:${gid}:600" ] && [ "$actual" = "$expected" ]; then
                    config_state="managed"
                else
                    config_state="unmanaged"
                fi
            fi
        fi
    fi

    probe_loopback_results

    say "ipn_tunnel_operation=status"
    say "ipn_tunnel_unit=${state}"
    say "ipn_tunnel_service=${service_state}"
    say "ipn_tunnel_autostart=${enabled_state}"
    say "ipn_tunnel_user=${user_state}"
    say "ipn_tunnel_binary=${binary_state}"
    say "ipn_tunnel_token_file=${token_state}"
    say "ipn_tunnel_config=${config_state}"
    if [ "$config_state" = "managed" ]; then
        say "ipn_tunnel_ingress=ok"
    else
        say "ipn_tunnel_ingress=fail"
    fi

    if command -v pgrep >/dev/null 2>&1; then
        count="$(pgrep -u "$SERVICE_USER" -fc '[c]loudflared' 2>/dev/null || true)"
        case "$count" in
            ''|*[!0-9]*) count=0 ;;
        esac
        if [ "$count" -ge 1 ]; then
            say "ipn_tunnel_processes=present"
        else
            say "ipn_tunnel_processes=absent"
        fi
    fi

    say "loopback_non_ipn_status=${NON_IPN_CODE}"
    say "loopback_wrong_method_status=${WRONG_METHOD_CODE}"
    say "loopback_unauth_post_status=${UNAUTH_POST_CODE}"

    if [ "$NON_IPN_CODE" = "404" ] && [ "$WRONG_METHOD_CODE" = "405" ] && [ "$UNAUTH_POST_CODE" = "401" ]; then
        say "loopback_preflight=ok"
    else
        say "loopback_preflight=fail"
    fi

    say "status=ok"
}

case "$OPERATION" in
    status) status_operation ;;
    install) install_operation ;;
    stop) stop_operation ;;
esac
