#!/usr/bin/env bash
set -euo pipefail
IFS=$'\n\t'

OPERATION="${1:-}"
APP_ROOT="$(pwd -P)"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
SERVICE_NAME="datn-queue-embeddings"
UNIT_PATH="/etc/systemd/system/${SERVICE_NAME}.service"
QA_TENANT_IDENTIFIER="nep-nha-qa17"
BATCH_MAX_TENANTS=5
BATCH_SLEEP_SECONDS=15
BATCH_EMBEDDINGS_PATTERN='[a]rtisan queue:work .*--queue=embeddings'

RUN_AS_WWW=()
PHP_BIN=""
UNIT_EXISTS="no"

say() {
    printf '%s\n' "$*"
}

fail() {
    printf 'error=%s\n' "$*" >&2
    exit 1
}

case "$OPERATION" in
    status|prepare|pilot|verify-pilot|batch|enable|disable) ;;
    *) fail "unsupported_operation" ;;
esac

case "$APP_ROOT" in
    /?*) ;;
    *) fail "app_root_must_be_absolute" ;;
esac
case "$APP_ROOT" in
    *[!A-Za-z0-9._/-]*) fail "app_root_unsupported_chars" ;;
esac
case "$UNIT_PATH" in
    *[!A-Za-z0-9._/-]*) fail "unit_path_unsupported_chars" ;;
esac

[ "$SCRIPT_DIR" = "$APP_ROOT/scripts/search-ops" ] || fail "untrusted_script_path"
[ "$(git -C "$APP_ROOT" rev-parse --show-toplevel 2>/dev/null || true)" = "$APP_ROOT" ] || fail "not_app_repository_root"
[ "$(git -C "$APP_ROOT" rev-parse --abbrev-ref HEAD 2>/dev/null || true)" = "main" ] || fail "checkout_not_main"

EXPECTED_SHA="${SEARCH_EXPECTED_SHA:-}"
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
if [ -n "$(git -C "$APP_ROOT" status --porcelain -- scripts/search-ops)" ]; then
    fail "script_directory_dirty_or_untracked"
fi
if ! git -C "$APP_ROOT" diff --quiet HEAD -- scripts/search-ops; then
    fail "script_directory_differs_from_head"
fi

for trusted_file in \
    "$SCRIPT_DIR/run.sh" \
    "$SCRIPT_DIR/ops.php" \
    "$SCRIPT_DIR/env-flags.php"; do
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

write_env_flags() {
    local helper="$SCRIPT_DIR/env-flags.php"

    if is_root; then
        "$PHP_BIN" "$helper" --file="$APP_ROOT/.env" "$@"
    elif [ -w "$APP_ROOT" ] && [ -w "$APP_ROOT/.env" ]; then
        "$PHP_BIN" "$helper" --file="$APP_ROOT/.env" "$@"
    elif sudo_available; then
        sudo -n "$PHP_BIN" "$helper" --file="$APP_ROOT/.env" "$@"
    else
        fail "env_not_writable_or_sudo_required"
    fi
}

rebuild_config_cache() {
    if ! run_artisan config:cache >/dev/null 2>&1; then
        say "config_cache=fail"
        return 1
    fi

    say "config_cache=rebuilt"
}

verify_flags() {
    local expected_search="$1"
    local expected_indexing="$2"
    local output actual_search actual_indexing

    if ! output="$(run_ops flags)"; then
        say "flags_probe=fail"
        return 1
    fi

    actual_search="$(printf '%s\n' "$output" | awk -F= '$1=="semantic_search_enabled"{print $2; exit}')"
    actual_indexing="$(printf '%s\n' "$output" | awk -F= '$1=="semantic_indexing_enabled"{print $2; exit}')"

    say "semantic_search_enabled=${actual_search:-unknown}"
    say "semantic_indexing_enabled=${actual_indexing:-unknown}"

    if [ "$actual_search" != "$expected_search" ] || [ "$actual_indexing" != "$expected_indexing" ]; then
        say "flags_verification=fail"
        return 1
    fi

    say "flags_verification=ok"
}

render_unit() {
    cat <<EOF
# Managed by DATN scripts/search-ops (search-operations workflow). Do not edit manually.
[Unit]
Description=DATN single embedding queue worker
After=network.target postgresql.service
ConditionPathExists=$APP_ROOT/artisan

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=$APP_ROOT
ExecStart=$PHP_BIN $APP_ROOT/artisan queue:work database --queue=embeddings --sleep=3 --tries=3 --backoff=30 --max-time=3600 --memory=256
Restart=always
RestartSec=5
Nice=19
CPUWeight=50
TimeoutStopSec=90

[Install]
WantedBy=multi-user.target
EOF
}

read_unit_file() {
    if is_root; then
        cat "$UNIT_PATH" 2>/dev/null || true
    elif sudo_available; then
        sudo -n cat "$UNIT_PATH" 2>/dev/null || true
    else
        cat "$UNIT_PATH" 2>/dev/null || true
    fi
}

embedding_worker_count() {
    local count
    count="$(pgrep -fc "$BATCH_EMBEDDINGS_PATTERN" 2>/dev/null || true)"
    case "$count" in
        ''|*[!0-9]*) count=0 ;;
    esac
    printf '%s' "$count"
}

service_check_safety() {
    local expected existing alt fragment count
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

    count="$(embedding_worker_count)"
    if [ "$count" -gt 1 ]; then
        fail "multiple_embedding_workers"
    fi
    if [ "$count" -eq 1 ] && [ "$UNIT_EXISTS" != "yes" ]; then
        fail "conflicting_embedding_worker"
    fi
    if [ "$count" -eq 1 ] && command -v systemctl >/dev/null 2>&1 && ! systemctl is-active --quiet "$SERVICE_NAME"; then
        fail "conflicting_embedding_worker"
    fi
}

install_embedding_unit() {
    local expected tmp

    if [ "$UNIT_EXISTS" = "yes" ]; then
        say "embedding_worker_unit=managed"
        return 0
    fi

    expected="$(render_unit)"
    tmp="/etc/systemd/system/.${SERVICE_NAME}.service.tmp.$$"

    if ! printf '%s\n' "$expected" | priv tee "$tmp" >/dev/null; then
        priv rm -f -- "$tmp" || true
        fail "unit_write_failed"
    fi
    if ! priv chmod 0644 "$tmp"; then
        priv rm -f -- "$tmp" || true
        fail "unit_chmod_failed"
    fi
    if ! priv mv -f -- "$tmp" "$UNIT_PATH"; then
        priv rm -f -- "$tmp" || true
        fail "unit_install_failed"
    fi

    UNIT_EXISTS="yes"
    say "embedding_worker_unit=installed"
}

start_embedding_worker() {
    local attempt count

    priv systemctl daemon-reload
    priv systemctl enable "$SERVICE_NAME" >/dev/null 2>&1 || fail "embedding_worker_enable_failed"
    priv systemctl restart "$SERVICE_NAME" || fail "embedding_worker_restart_failed"

    attempt=0
    while [ "$attempt" -lt 5 ]; do
        if systemctl is-active --quiet "$SERVICE_NAME"; then
            break
        fi
        sleep 1
        attempt=$((attempt + 1))
    done
    systemctl is-active --quiet "$SERVICE_NAME" || fail "embedding_worker_service_inactive"

    attempt=0
    count="$(embedding_worker_count)"
    while [ "$attempt" -lt 5 ] && [ "$count" -ne 1 ]; do
        sleep 1
        count="$(embedding_worker_count)"
        attempt=$((attempt + 1))
    done

    if [ "$count" -ne 1 ]; then
        fail "embedding_worker_count_mismatch"
    fi

    say "embedding_worker_service=active"
    say "embedding_worker_processes=$count"
}

prepare_operation() {
    require_privileges
    configure_runtime_user

    [ -f "$APP_ROOT/.env" ] || fail "env_file_missing"
    [ -d "$APP_ROOT/bootstrap/cache" ] || fail "bootstrap_cache_missing"

    if ! run_artisan --version >/dev/null 2>&1; then
        fail "laravel_cli_unavailable_for_runtime_user"
    fi

    if ! run_ops prepare-preflight; then
        say "prepare=fail"
        exit 1
    fi

    service_check_safety
    install_embedding_unit
    start_embedding_worker

    if ! write_env_flags \
        "--set=SEMANTIC_INDEXING_ENABLED=true" \
        "--set=SEMANTIC_SEARCH_ENABLED=false"; then
        say "prepare=fail"
        exit 1
    fi

    if ! rebuild_config_cache; then
        say "prepare=fail"
        exit 1
    fi

    if ! verify_flags no yes; then
        say "prepare=fail"
        exit 1
    fi

    start_embedding_worker
    say "prepare=ok"
}

pilot_operation() {
    configure_runtime_user
    local qa_id

    if ! qa_id="$(run_ops qa-tenant-id)"; then
        say "pilot=fail"
        exit 1
    fi

    case "$qa_id" in
        ''|*[!A-Za-z0-9._-]*) fail "qa_tenant_id_invalid" ;;
    esac

    if ! command -v systemctl >/dev/null 2>&1 || ! systemctl is-active --quiet "$SERVICE_NAME"; then
        fail "embedding_worker_service_inactive"
    fi

    say "qa_tenant=$QA_TENANT_IDENTIFIER"

    if ! run_artisan search:reindex "--tenant=$qa_id"; then
        say "pilot=fail"
        exit 1
    fi

    say "pilot=ok"
}

verify_pilot_operation() {
    configure_runtime_user

    if ! run_ops verify-pilot; then
        exit 1
    fi
}

batch_operation() {
    configure_runtime_user
    local flags_output indexing candidates output id index total
    local -a tenant_ids=()

    if ! flags_output="$(run_ops flags)"; then
        fail "flags_probe_failed"
    fi

    indexing="$(printf '%s\n' "$flags_output" | awk -F= '$1=="semantic_indexing_enabled"{print $2; exit}')"
    if [ "$indexing" != "yes" ]; then
        fail "indexing_disabled"
    fi

    if ! command -v systemctl >/dev/null 2>&1 || ! systemctl is-active --quiet "$SERVICE_NAME"; then
        fail "embedding_worker_service_inactive"
    fi

    if ! candidates="$(run_ops batch-candidates "--limit=$BATCH_MAX_TENANTS")"; then
        say "batch=fail"
        exit 1
    fi

    printf '%s\n' "$candidates"
    mapfile -t tenant_ids < <(printf '%s\n' "$candidates" | awk -F= '$1=="batch_tenant"{print $2}')

    total="${#tenant_ids[@]}"

    if [ "$total" -eq 0 ]; then
        say "batch_count=0"
        say "batch=ok"
        return 0
    fi

    if [ "$total" -gt "$BATCH_MAX_TENANTS" ]; then
        fail "batch_limit_exceeded"
    fi

    index=0
    for id in "${tenant_ids[@]}"; do
        case "$id" in
            ''|*[!A-Za-z0-9._-]*) fail "batch_tenant_id_invalid" ;;
        esac

        if ! run_artisan search:reindex "--tenant=$id"; then
            say "batch=fail"
            exit 1
        fi

        index=$((index + 1))
        if [ "$index" -lt "$total" ]; then
            sleep "$BATCH_SLEEP_SECONDS"
        fi
    done

    say "batch_count=$total"
    say "batch=ok"
}

enable_operation() {
    require_privileges
    configure_runtime_user

    service_check_safety
    if [ "$UNIT_EXISTS" != "yes" ]; then
        fail "prepare_required_unit_missing"
    fi

    if ! run_ops enable-preflight; then
        say "enable=fail"
        exit 1
    fi

    if ! write_env_flags \
        "--set=SEMANTIC_SEARCH_ENABLED=true" \
        "--set=SEMANTIC_INDEXING_ENABLED=true"; then
        say "enable=fail"
        exit 1
    fi

    if ! rebuild_config_cache; then
        say "enable=fail"
        exit 1
    fi

    if ! verify_flags yes yes; then
        say "enable=fail"
        exit 1
    fi

    start_embedding_worker
    say "enable=ok"
}

disable_operation() {
    configure_runtime_user

    if ! write_env_flags \
        "--set=SEMANTIC_SEARCH_ENABLED=false" \
        "--set=SEMANTIC_INDEXING_ENABLED=false"; then
        say "disable=fail"
        exit 1
    fi

    if ! rebuild_config_cache; then
        say "disable=fail"
        exit 1
    fi

    if ! verify_flags no no; then
        say "disable=fail"
        exit 1
    fi

    if [ -f "$UNIT_PATH" ] && [ ! -L "$UNIT_PATH" ]; then
        local expected existing
        expected="$(render_unit)"
        existing="$(read_unit_file)"
        if [ "$existing" = "$expected" ]; then
            if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet "$SERVICE_NAME"; then
                if is_root || sudo_available; then
                    if priv systemctl stop "$SERVICE_NAME"; then
                        say "embedding_worker_service=stopped"
                    else
                        say "embedding_worker_service=stop_failed"
                    fi
                else
                    say "embedding_worker_service=not_stopped_no_privilege"
                fi
            else
                say "embedding_worker_service=inactive"
            fi
        else
            say "embedding_worker_service=untouched_unmanaged"
        fi
    else
        say "embedding_worker_service=missing"
    fi

    say "disable=ok"
}

status_operation() {
    configure_runtime_user
    local unit_state service_state processes expected existing

    if ! run_ops status; then
        fail "status_failed"
    fi

    unit_state="missing"
    if [ -f "$UNIT_PATH" ] && [ ! -L "$UNIT_PATH" ]; then
        expected="$(render_unit)"
        existing="$(read_unit_file)"
        if [ "$existing" = "$expected" ]; then
            unit_state="managed"
        else
            unit_state="unmanaged"
        fi
    fi

    service_state="unavailable"
    if command -v systemctl >/dev/null 2>&1; then
        if systemctl is-active --quiet "$SERVICE_NAME"; then
            service_state="active"
        else
            service_state="inactive"
        fi
    fi

    processes="$(embedding_worker_count)"

    say "embedding_worker_unit=$unit_state"
    say "embedding_worker_service=$service_state"
    say "embedding_worker_processes=$processes"
}

case "$OPERATION" in
    status) status_operation ;;
    prepare) prepare_operation ;;
    pilot) pilot_operation ;;
    verify-pilot) verify_pilot_operation ;;
    batch) batch_operation ;;
    enable) enable_operation ;;
    disable) disable_operation ;;
esac
