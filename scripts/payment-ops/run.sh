#!/usr/bin/env bash
set -euo pipefail
IFS=$'\n\t'

OPERATION="${1:-}"
APP_ROOT="$(pwd -P)"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
PHP_BIN=""
RUN_AS_WWW=()

IPN_LISTEN_ADDR="127.0.0.1:18081"
IPN_LISTEN_PORT="18081"
NGINX_AVAILABLE="/etc/nginx/sites-available/datn-payment-ipn.conf"
NGINX_ENABLED="/etc/nginx/sites-enabled/datn-payment-ipn.conf"
NGINX_CONFD="/etc/nginx/conf.d/datn-payment-ipn.conf"
QA_TENANT_HOST="nep-nha-qa17.localhost"

TIMER_CRON="/etc/cron.d/datn-payment-expiry"
TIMER_MARKER="# Managed by DATN scripts/payment-ops (payment-sandbox workflow). Do not edit manually."
EXPIRY_COMMAND_REGEX='^payments:expire-bank-hub$'

say() {
    printf '%s\n' "$*"
}

fail() {
    printf 'error=%s\n' "$*" >&2
    exit 1
}

case "$OPERATION" in
    status|ipn-setup|ipn-remove|timer-install|timer-remove) ;;
    *) fail "unsupported_operation" ;;
esac

case "$APP_ROOT" in
    /?*) ;;
    *) fail "app_root_must_be_absolute" ;;
esac
case "$APP_ROOT" in
    *[!A-Za-z0-9._/-]*) fail "app_root_unsupported_chars" ;;
esac

[ "$SCRIPT_DIR" = "$APP_ROOT/scripts/payment-ops" ] || fail "untrusted_script_path"
[ "$(git -C "$APP_ROOT" rev-parse --show-toplevel 2>/dev/null || true)" = "$APP_ROOT" ] || fail "not_app_repository_root"
[ "$(git -C "$APP_ROOT" rev-parse --abbrev-ref HEAD 2>/dev/null || true)" = "main" ] || fail "checkout_not_main"

EXPECTED_SHA="${PAYMENT_EXPECTED_SHA:-}"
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
if [ -n "$(git -C "$APP_ROOT" status --porcelain -- scripts/payment-ops)" ]; then
    fail "script_directory_dirty_or_untracked"
fi
if ! git -C "$APP_ROOT" diff --quiet HEAD -- scripts/payment-ops; then
    fail "script_directory_differs_from_head"
fi

for trusted_file in \
    "$SCRIPT_DIR/run.sh" \
    "$SCRIPT_DIR/ops.php"; do
    if [ ! -f "$trusted_file" ] || [ -L "$trusted_file" ]; then
        fail "trusted_script_file_missing"
    fi
done

if command -v php >/dev/null 2>&1; then
    PHP_BIN="$(command -v php)"
fi
case "$PHP_BIN" in
    /*) ;;
    *) fail "php_unavailable" ;;
esac
case "$PHP_BIN" in
    *[!A-Za-z0-9._/-]*) fail "php_path_unsupported_chars" ;;
esac
[ -x "$PHP_BIN" ] || fail "php_not_executable"

is_root() {
    [ "$(id -u 2>/dev/null || echo 1)" -eq 0 ]
}

sudo_available() {
    command -v sudo >/dev/null 2>&1 && sudo -n true >/dev/null 2>&1
}

can_privilege() {
    is_root || sudo_available
}

require_privileges() {
    can_privilege || fail "root_or_passwordless_sudo_required"
}

priv() {
    if is_root; then
        "$@"
    else
        sudo -n "$@"
    fi
}

read_privileged() {
    if is_root; then
        cat "$1" 2>/dev/null || true
    elif sudo_available; then
        sudo -n cat "$1" 2>/dev/null || true
    else
        cat "$1" 2>/dev/null || true
    fi
}

configure_runtime_user() {
    RUN_AS_WWW=()

    if is_root; then
        command -v runuser >/dev/null 2>&1 || fail "runuser_unavailable"
        runuser -u www-data -- true >/dev/null 2>&1 || fail "www_data_unavailable"
        RUN_AS_WWW=(runuser -u www-data --)
    elif sudo_available && sudo -n -u www-data -- true >/dev/null 2>&1; then
        RUN_AS_WWW=(sudo -n -u www-data --)
    fi
}

run_php() {
    if [ "${#RUN_AS_WWW[@]}" -gt 0 ]; then
        "${RUN_AS_WWW[@]}" "$PHP_BIN" "$@"
    else
        "$PHP_BIN" "$@"
    fi
}

run_artisan() {
    run_php "$APP_ROOT/artisan" "$@"
}

run_ops() {
    run_php "$SCRIPT_DIR/ops.php" "$@"
}

detect_expiry_command() {
    local raw count

    raw="$(run_artisan list --raw 2>/dev/null | awk 'NF>=1 {print $1}' | grep -E "$EXPIRY_COMMAND_REGEX" | sort -u || true)"
    count="$(printf '%s\n' "$raw" | sed '/^$/d' | wc -l | tr -d ' ')"

    if [ "$count" != "1" ]; then
        return 1
    fi

    printf '%s\n' "$raw" | sed -n '1p'
}

port_state() {
    local port="$1" out

    if ! command -v ss >/dev/null 2>&1; then
        return 2
    fi

    out="$(ss -ltnH 2>/dev/null || ss -ltn 2>/dev/null || true)"
    if printf '%s\n' "$out" | grep -Eq "[:.]${port}[[:space:]]"; then
        return 0
    fi

    return 1
}

render_nginx_config() {
    cat <<'EOF'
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
EOF
}

render_timer_config() {
    local command="$1"

    cat <<EOF
$TIMER_MARKER
SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * www-data cd $APP_ROOT && $PHP_BIN artisan $command >> storage/logs/payment-expiry.log 2>&1
EOF
}

nginx_config_output() {
    local out=""

    if [ "$(id -u 2>/dev/null || echo 1)" -eq 0 ] || can_privilege; then
        out="$(priv nginx -T 2>/dev/null || true)"
    fi
    if [ -z "$out" ]; then
        out="$(nginx -T 2>/dev/null || true)"
    fi

    printf '%s' "$out"
}

status_operation() {
    configure_runtime_user

    if ! run_ops status; then
        fail "status_failed"
    fi

    local expiry_command expiry_ready=no
    if expiry_command="$(detect_expiry_command)"; then
        expiry_ready=yes
    else
        expiry_command=""
    fi
    say "expiry_command_ready=$expiry_ready"

    local body code avail_http=no avail_value=no
    body="$(mktemp 2>/dev/null || printf '/tmp/datn-payment-avail.%s' "$$")"
    code="$(curl --ipv4 --noproxy '*' --silent --show-error --max-time 10 \
        --header "Host: $QA_TENANT_HOST" \
        --header 'Accept: application/json' \
        --output "$body" --write-out '%{http_code}' \
        'http://127.0.0.1/api/checkout/sepay-bank-hub' 2>/dev/null || true)"
    if [ "$code" = "200" ]; then
        avail_http=yes
        if grep -Eq '"available"[[:space:]]*:[[:space:]]*true' "$body" 2>/dev/null; then
            avail_value=yes
        fi
    fi
    rm -f -- "$body" 2>/dev/null || true
    say "qa_availability_http_ok=$avail_http"
    say "qa_availability_available=$avail_value"

    local ipn_code ipn_401=no
    ipn_code="$(curl --ipv4 --noproxy '*' --silent --show-error --max-time 10 \
        --request POST --header 'Host: localhost' \
        --header 'Content-Type: application/json' \
        --header 'Authorization: Apikey invalid-probe' \
        --data '{}' --output /dev/null --write-out '%{http_code}' \
        'http://127.0.0.1/api/webhooks/sepay-bank-hub' 2>/dev/null || true)"
    if [ "$ipn_code" = "401" ]; then
        ipn_401=yes
    fi
    say "ipn_local_invalid_auth_401=$ipn_401"

    local nginx_bin=no nginx_out="" tls_config=no tls_listener=no nginx_service=no
    if command -v nginx >/dev/null 2>&1; then
        nginx_bin=yes
        nginx_out="$(nginx_config_output)"
        if printf '%s\n' "$nginx_out" | grep -Eq '^[[:space:]]*listen[[:space:]]+[^;]*443[^;]*ssl'; then
            tls_config=yes
        fi
    fi
    say "nginx_binary=$nginx_bin"
    say "nginx_tls_config=$tls_config"

    local sockets=""
    if command -v ss >/dev/null 2>&1; then
        sockets="$(ss -ltnH 2>/dev/null || ss -ltn 2>/dev/null || true)"
    fi
    if printf '%s\n' "$sockets" | grep -Eq '[:.]443[[:space:]]'; then
        tls_listener=yes
    elif awk 'NR>1 && $4=="0A" && $2 ~ /:01BB$/ {found=1} END {exit found?0:1}' \
        /proc/net/tcp /proc/net/tcp6 2>/dev/null; then
        tls_listener=yes
    fi
    say "nginx_tls_listener=$tls_listener"

    if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet nginx; then
        nginx_service=yes
    fi
    say "nginx_service_active=$nginx_service"

    local cf_bin=no cf_service=no cf_process=no
    if command -v cloudflared >/dev/null 2>&1; then
        cf_bin=yes
    fi
    if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet cloudflared; then
        cf_service=yes
    fi
    if command -v pgrep >/dev/null 2>&1 && pgrep -f '[c]loudflared' >/dev/null 2>&1; then
        cf_process=yes
    fi
    say "cloudflared_binary=$cf_bin"
    say "cloudflared_service_active=$cf_service"
    say "cloudflared_process=$cf_process"

    local schedule_cron=no schedule_systemd=no schedule_present=no
    if [ -f /etc/cron.d/datn-scheduler ] && grep -Eq 'schedule:(run|work)' /etc/cron.d/datn-scheduler 2>/dev/null; then
        schedule_cron=yes
    fi
    if [ "$schedule_cron" = no ]; then
        if grep -qsE 'schedule:(run|work)' /etc/crontab /etc/cron.d/* 2>/dev/null; then
            schedule_cron=yes
        fi
    fi
    if [ "$schedule_cron" = no ] && command -v crontab >/dev/null 2>&1; then
        if crontab -u www-data -l 2>/dev/null | grep -Eq 'schedule:(run|work)'; then
            schedule_cron=yes
        elif crontab -l 2>/dev/null | grep -Eq 'schedule:(run|work)'; then
            schedule_cron=yes
        fi
    fi
    if command -v systemctl >/dev/null 2>&1; then
        local unit
        for unit in datn-scheduler.service datn-scheduler.timer datn-schedule.service datn-schedule.timer; do
            if systemctl is-active --quiet "$unit" 2>/dev/null || systemctl is-enabled --quiet "$unit" 2>/dev/null; then
                schedule_systemd=yes
                break
            fi
        done
    fi
    if [ "$schedule_systemd" = no ]; then
        if grep -RqsE 'artisan[[:space:]]+schedule:(run|work)' \
            /etc/systemd/system /lib/systemd/system /usr/lib/systemd/system 2>/dev/null; then
            schedule_systemd=yes
        fi
    fi
    if [ "$schedule_cron" = yes ] || [ "$schedule_systemd" = yes ]; then
        schedule_present=yes
    fi
    say "schedule_runner_cron=$schedule_cron"
    say "schedule_runner_systemd=$schedule_systemd"
    say "schedule_runner_present=$schedule_present"

    local ipn_config=no ipn_enabled=no ipn_listening=no
    if [ -f "$NGINX_AVAILABLE" ] && [ ! -L "$NGINX_AVAILABLE" ]; then
        if [ "$(read_privileged "$NGINX_AVAILABLE")" = "$(render_nginx_config)" ]; then
            ipn_config=yes
        fi
    fi
    if [ -L "$NGINX_ENABLED" ] && [ "$(readlink -- "$NGINX_ENABLED" 2>/dev/null || true)" = "$NGINX_AVAILABLE" ]; then
        ipn_enabled=yes
    fi
    if port_state "$IPN_LISTEN_PORT"; then
        ipn_listening=yes
    fi
    say "ipn_listener_config_managed=$ipn_config"
    say "ipn_listener_enabled=$ipn_enabled"
    say "ipn_listener_port_open=$ipn_listening"

    local timer_present=no timer_managed=no existing=""
    if [ -f "$TIMER_CRON" ] && [ ! -L "$TIMER_CRON" ]; then
        timer_present=yes
        existing="$(read_privileged "$TIMER_CRON")"
        if [ -n "$expiry_command" ] && [ "$existing" = "$(render_timer_config "$expiry_command")" ]; then
            timer_managed=yes
        fi
    fi
    say "expiry_timer_present=$timer_present"
    say "expiry_timer_managed=$timer_managed"

    say "status_ok=yes"
}

nginx_paths_conflict() {
    if [ -e "$NGINX_CONFD" ] || [ -L "$NGINX_CONFD" ]; then
        fail "conflicting_nginx_confd_path"
    fi

    if [ -e "$NGINX_ENABLED" ] || [ -L "$NGINX_ENABLED" ]; then
        if [ ! -L "$NGINX_ENABLED" ]; then
            fail "conflicting_nginx_enabled_path"
        fi
        if [ "$(readlink -- "$NGINX_ENABLED" 2>/dev/null || true)" != "$NGINX_AVAILABLE" ]; then
            fail "conflicting_nginx_enabled_link"
        fi
    fi
}

rollback_nginx_install() {
    local created_link="$1" created_config="$2"

    if [ "$created_link" = yes ] && { [ -L "$NGINX_ENABLED" ] || [ -e "$NGINX_ENABLED" ]; }; then
        priv rm -f -- "$NGINX_ENABLED" >/dev/null 2>&1 || true
    fi
    if [ "$created_config" = yes ] && { [ -f "$NGINX_AVAILABLE" ] || [ -L "$NGINX_AVAILABLE" ]; }; then
        priv rm -f -- "$NGINX_AVAILABLE" >/dev/null 2>&1 || true
    fi
    priv nginx -t >/dev/null 2>&1 || true
}

ipn_setup_operation() {
    require_privileges

    command -v nginx >/dev/null 2>&1 || fail "nginx_unavailable"
    command -v systemctl >/dev/null 2>&1 || fail "systemctl_unavailable"
    command -v ss >/dev/null 2>&1 || fail "ss_unavailable"
    [ -d /etc/nginx/sites-available ] || fail "nginx_sites_available_missing"
    [ -d /etc/nginx/sites-enabled ] || fail "nginx_sites_enabled_missing"

    nginx_paths_conflict

    local expected existing conf_managed=no created_config=no created_link=no
    expected="$(render_nginx_config)"

    if [ -e "$NGINX_AVAILABLE" ] || [ -L "$NGINX_AVAILABLE" ]; then
        if [ ! -f "$NGINX_AVAILABLE" ] || [ -L "$NGINX_AVAILABLE" ]; then
            fail "existing_nginx_config_invalid"
        fi
        existing="$(read_privileged "$NGINX_AVAILABLE")"
        if [ "$existing" != "$expected" ]; then
            fail "existing_nginx_config_differs_refusing_overwrite"
        fi
        conf_managed=yes
    fi

    local before_out before_matches
    if ! before_out="$(priv nginx -T 2>/dev/null)"; then
        fail "nginx_config_invalid_before_change"
    fi
    before_matches="$(printf '%s\n' "$before_out" | grep -Ec "^[[:space:]]*listen[[:space:]]+[^;]*[:.]${IPN_LISTEN_PORT}([[:space:];]|$)" || true)"
    if [ "$conf_managed" = yes ]; then
        if [ "$before_matches" -gt 1 ]; then
            fail "conflicting_nginx_listener_port"
        fi
    else
        if [ "$before_matches" -gt 0 ]; then
            fail "conflicting_nginx_listener_port"
        fi
    fi

    if [ "$conf_managed" = no ]; then
        if port_state "$IPN_LISTEN_PORT"; then
            fail "conflicting_port_in_use"
        fi
    fi

    if [ "$conf_managed" = no ]; then
        local tmp="/etc/nginx/sites-available/.datn-payment-ipn.conf.tmp.$$"
        if ! printf '%s\n' "$expected" | priv tee "$tmp" >/dev/null; then
            priv rm -f -- "$tmp" >/dev/null 2>&1 || true
            fail "nginx_config_write_failed"
        fi
        if ! priv chmod 0644 "$tmp"; then
            priv rm -f -- "$tmp" >/dev/null 2>&1 || true
            fail "nginx_config_chmod_failed"
        fi
        if ! priv mv -f -- "$tmp" "$NGINX_AVAILABLE"; then
            priv rm -f -- "$tmp" >/dev/null 2>&1 || true
            fail "nginx_config_install_failed"
        fi
        created_config=yes
    fi

    if [ ! -L "$NGINX_ENABLED" ]; then
        if [ -e "$NGINX_ENABLED" ]; then
            fail "conflicting_nginx_enabled_path"
        fi
        if ! priv ln -s "$NGINX_AVAILABLE" "$NGINX_ENABLED"; then
            rollback_nginx_install "$created_link" "$created_config"
            fail "nginx_enable_failed"
        fi
        created_link=yes
    fi

    if ! priv nginx -t >/dev/null 2>&1; then
        rollback_nginx_install "$created_link" "$created_config"
        say "nginx_test=fail"
        fail "nginx_test_failed_rolled_back"
    fi
    say "nginx_test=ok"

    local changed=no
    if [ "$created_config" = yes ] || [ "$created_link" = yes ]; then
        changed=yes
    fi

    local listening=no
    if port_state "$IPN_LISTEN_PORT"; then
        listening=yes
    fi
    if [ "$changed" = yes ] || [ "$listening" = no ]; then
        if ! priv systemctl reload nginx >/dev/null 2>&1; then
            rollback_nginx_install "$created_link" "$created_config"
            priv systemctl reload nginx >/dev/null 2>&1 || true
            say "nginx_reload=fail"
            fail "nginx_reload_failed_rolled_back"
        fi
        say "nginx_reload=ok"
    else
        say "nginx_reload=skipped"
    fi

    local attempt=0
    while [ "$attempt" -lt 5 ]; do
        if port_state "$IPN_LISTEN_PORT"; then
            listening=yes
            break
        fi
        listening=no
        sleep 1
        attempt=$((attempt + 1))
    done

    if [ "$listening" != yes ]; then
        rollback_nginx_install "$created_link" "$created_config"
        priv systemctl reload nginx >/dev/null 2>&1 || true
        fail "ipn_listener_not_listening"
    fi
    say "ipn_listener_port_open=yes"

    local root_code path_code other_code
    root_code="$(curl --ipv4 --noproxy '*' --silent --show-error --max-time 5 \
        --output /dev/null --write-out '%{http_code}' "http://${IPN_LISTEN_ADDR}/" 2>/dev/null || true)"
    path_code="$(curl --ipv4 --noproxy '*' --silent --show-error --max-time 5 \
        --output /dev/null --write-out '%{http_code}' "http://${IPN_LISTEN_ADDR}/api/webhooks/sepay-bank-hub" 2>/dev/null || true)"
    other_code="$(curl --ipv4 --noproxy '*' --silent --show-error --max-time 5 \
        --request POST --header 'Content-Type: application/json' --data '{}' \
        --output /dev/null --write-out '%{http_code}' "http://${IPN_LISTEN_ADDR}/api/webhooks/sepay-bank-hub/extra" 2>/dev/null || true)"

    if [ "$root_code" != "404" ] || [ "$path_code" != "405" ] || [ "$other_code" != "404" ]; then
        rollback_nginx_install "$created_link" "$created_config"
        priv systemctl reload nginx >/dev/null 2>&1 || true
        say "ipn_listener_fail_closed=no"
        fail "ipn_listener_not_fail_closed"
    fi
    say "ipn_listener_fail_closed=yes"
    say "ipn_listener_config=managed"
    say "ipn_listener_changed=$changed"
    say "cloudflare_tunnel=operator_required"
}

remove_managed_nginx() {
    local created_restore_link=no

    nginx_paths_conflict

    local exists_config=no exists_link=no
    if [ -e "$NGINX_AVAILABLE" ] || [ -L "$NGINX_AVAILABLE" ]; then
        if [ ! -f "$NGINX_AVAILABLE" ] || [ -L "$NGINX_AVAILABLE" ]; then
            fail "existing_nginx_config_invalid"
        fi
        if [ "$(read_privileged "$NGINX_AVAILABLE")" != "$(render_nginx_config)" ]; then
            fail "unmanaged_nginx_config_refusing_remove"
        fi
        exists_config=yes
    fi
    if [ -L "$NGINX_ENABLED" ]; then
        exists_link=yes
    fi

    if [ "$exists_config" = no ] && [ "$exists_link" = no ]; then
        say "ipn_listener=absent"
        return 0
    fi

    if [ "$exists_link" = yes ]; then
        if ! priv rm -f -- "$NGINX_ENABLED" >/dev/null 2>&1; then
            fail "nginx_disable_failed"
        fi
        if ! priv nginx -t >/dev/null 2>&1; then
            priv ln -s "$NGINX_AVAILABLE" "$NGINX_ENABLED" >/dev/null 2>&1 || true
            fail "nginx_test_failed_restored"
        fi
        if ! priv systemctl reload nginx >/dev/null 2>&1; then
            priv ln -s "$NGINX_AVAILABLE" "$NGINX_ENABLED" >/dev/null 2>&1 || true
            priv systemctl reload nginx >/dev/null 2>&1 || true
            fail "nginx_reload_failed_restored"
        fi
    fi

    if [ "$exists_config" = yes ]; then
        if ! priv rm -f -- "$NGINX_AVAILABLE" >/dev/null 2>&1; then
            fail "nginx_config_remove_failed"
        fi
    fi

    if [ "$exists_link" != yes ]; then
        say "ipn_listener=removed"
        return 0
    fi

    local attempt=0
    while [ "$attempt" -lt 5 ]; do
        if ! port_state "$IPN_LISTEN_PORT"; then
            say "ipn_listener_port_open=no"
            say "ipn_listener=removed"
            return 0
        fi
        sleep 1
        attempt=$((attempt + 1))
    done

    fail "ipn_listener_port_still_open"
}

ipn_remove_operation() {
    require_privileges

    command -v nginx >/dev/null 2>&1 || fail "nginx_unavailable"
    command -v systemctl >/dev/null 2>&1 || fail "systemctl_unavailable"
    command -v ss >/dev/null 2>&1 || fail "ss_unavailable"

    remove_managed_nginx
}

timer_install_operation() {
    require_privileges

    [ -d /etc/cron.d ] || fail "cron_d_unavailable"
    configure_runtime_user
    run_artisan --version >/dev/null 2>&1 || fail "laravel_cli_unavailable_for_runtime_user"

    local expiry_command
    if ! expiry_command="$(detect_expiry_command)"; then
        fail "expiry_command_not_verified"
    fi
    case "$expiry_command" in
        ''|*[!a-z0-9:-]*) fail "expiry_command_invalid" ;;
    esac

    local expected existing
    expected="$(render_timer_config "$expiry_command")"

    if [ -e "$TIMER_CRON" ] || [ -L "$TIMER_CRON" ]; then
        if [ ! -f "$TIMER_CRON" ] || [ -L "$TIMER_CRON" ]; then
            fail "existing_timer_path_invalid"
        fi
        existing="$(read_privileged "$TIMER_CRON")"
        if [ "$existing" != "$expected" ]; then
            fail "existing_timer_differs_refusing_overwrite"
        fi
        say "expiry_command=verified"
        say "expiry_timer=managed"
        return 0
    fi

    local tmp="/etc/cron.d/.datn-payment-expiry.tmp.$$"
    if ! printf '%s\n' "$expected" | priv tee "$tmp" >/dev/null; then
        priv rm -f -- "$tmp" >/dev/null 2>&1 || true
        fail "timer_write_failed"
    fi
    if ! priv chmod 0644 "$tmp"; then
        priv rm -f -- "$tmp" >/dev/null 2>&1 || true
        fail "timer_chmod_failed"
    fi
    priv chown root:root "$tmp" >/dev/null 2>&1 || true
    if ! priv mv -f -- "$tmp" "$TIMER_CRON"; then
        priv rm -f -- "$tmp" >/dev/null 2>&1 || true
        fail "timer_install_failed"
    fi

    say "expiry_command=verified"
    say "expiry_timer=installed"
}

timer_remove_operation() {
    require_privileges

    if [ ! -e "$TIMER_CRON" ] && [ ! -L "$TIMER_CRON" ]; then
        say "expiry_timer=absent"
        return 0
    fi

    if [ ! -f "$TIMER_CRON" ] || [ -L "$TIMER_CRON" ]; then
        fail "existing_timer_path_invalid"
    fi

    local existing line_count line1 line2 line3 line4
    existing="$(read_privileged "$TIMER_CRON")"
    line_count="$(printf '%s\n' "$existing" | sed '/^$/d' | wc -l | tr -d ' ')"

    line1="$(printf '%s\n' "$existing" | sed -n '1p')"
    line2="$(printf '%s\n' "$existing" | sed -n '2p')"
    line3="$(printf '%s\n' "$existing" | sed -n '3p')"
    line4="$(printf '%s\n' "$existing" | sed -n '4p')"

    if [ "$line_count" != "4" ] \
        || [ "$line1" != "$TIMER_MARKER" ] \
        || [ "$line2" != "SHELL=/bin/sh" ] \
        || [ "$line3" != "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin" ]; then
        fail "unmanaged_timer_refusing_remove"
    fi

    local prefix="* * * * * www-data cd $APP_ROOT && $PHP_BIN artisan "
    local suffix=" >> storage/logs/payment-expiry.log 2>&1"
    local rest command_part

    case "$line4" in
        "$prefix"*) rest="${line4#"$prefix"}" ;;
        *) fail "unmanaged_timer_refusing_remove" ;;
    esac
    case "$rest" in
        *"$suffix") command_part="${rest%"$suffix"}" ;;
        *) fail "unmanaged_timer_refusing_remove" ;;
    esac

    printf '%s' "$command_part" | grep -Eq "$EXPIRY_COMMAND_REGEX" || fail "unmanaged_timer_refusing_remove"

    if ! priv rm -f -- "$TIMER_CRON" >/dev/null 2>&1; then
        fail "timer_remove_failed"
    fi

    say "expiry_timer=removed"
}

case "$OPERATION" in
    status) status_operation ;;
    ipn-setup) ipn_setup_operation ;;
    ipn-remove) ipn_remove_operation ;;
    timer-install) timer_install_operation ;;
    timer-remove) timer_remove_operation ;;
esac
