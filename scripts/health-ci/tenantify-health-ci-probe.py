#!/usr/bin/python3 -I
"""Health-only probe: no tenant identities, raw command output, or credentials leave this process."""
import collections
import json
import os
import pwd
import re
import subprocess
import sys
import time

APP = "/var/www/datn/backend"
LOCK = "/var/lib/tenantify-health-ci/probe.lock"
ANSI = re.compile(r"\x1b\[[0-?]*[ -/]*[@-~]")
ROW = re.compile(r"storefront=(\S+) homepage=(\S+) status=(\S+) shop_info=(\S+) outcome=(\S+)")
STATUSES = {"healthy", "failed", "maintenance", "closed", "unchecked_deadline", "subscription_closed"}
ALLOWED_OVERALL = {"required_probes_passed", "required_probes_passed_with_incomplete_coverage"}
ALLOWED_COVERAGE = {"all_discovered_active_managed_hosts_healthy", "incomplete", "skipped_no_eligible_managed_host", "discovery_failed", "not_checked"}

def safe_http(value):
    return int(value) if re.fullmatch(r"[1-5][0-9]{2}", value) else None

def parse(output, exit_code):
    rows, seen, api, summaries = [], set(), [], []
    valid = True
    for line in output.splitlines():
        line = ANSI.sub("", line).strip()
        if line.startswith("api_up: "):
            api.append(safe_http(line.split(": ", 1)[1]))
        elif line.startswith("storefront="):
            match = ROW.fullmatch(line)
            if not match:
                valid = False
                continue
            host, homepage, status, shop_info, outcome = match.groups()
            if host in seen:
                valid = False
            seen.add(host)
            rows.append({
                "ordinal": len(rows) + 1,
                "homepage_http": safe_http(homepage),
                "storefront_status_http": safe_http(status),
                "shop_info_http": safe_http(shop_info),
                "outcome": outcome if outcome in STATUSES else "unverified",
            })
        elif line.startswith("HEALTH_CHECK_SUMMARY "):
            try:
                summary = json.loads(line.split(" ", 1)[1])
                if isinstance(summary, dict):
                    summaries.append(summary)
                else:
                    valid = False
            except (ValueError, TypeError):
                valid = False
    if len(api) != 1 or len(summaries) != 1:
        valid = False
    summary = summaries[0] if len(summaries) == 1 else {}
    keys = (
        "active_tenants", "managed_hosts", "healthy_hosts", "active_with_healthy_managed_host",
        "active_without_healthy_managed_host", "failed_hosts", "deadline_unchecked_hosts",
        "active_without_domains", "active_without_eligible_managed_host", "invalid_registered_domains",
        "maintenance_hosts", "closed_hosts", "legacy_nonpublic_aliases_unchecked",
        "custom_domains_unchecked", "unverified_domains_unchecked", "unrouted_domains_unchecked",
    )
    # Legacy schema remains strict all-open. Partial v2 fields must fail closed,
    # not fall back to schema 1. Schema 2 reports intentional closure separately.
    verified_keys = (
        "subscription_closed_hosts", "active_with_verified_managed_host",
        "active_without_verified_managed_host", "active_with_subscription_closed_only_managed_host",
        "active_with_mixed_sale_policy_managed_hosts",
    )
    schema = 2 if any(k in summary for k in verified_keys) else 1
    if schema == 2:
        keys += verified_keys
    counts = {k: summary.get(k) if type(summary.get(k)) is int and summary[k] >= 0 else None for k in keys}
    managed = counts["managed_hosts"]
    active = counts["active_tenants"]
    n_home = sum(r["homepage_http"] == 200 for r in rows)
    n_status = sum(r["storefront_status_http"] == 200 for r in rows)
    n_info = sum(r["shop_info_http"] == 200 for r in rows)
    n_healthy = sum(r["outcome"] == "healthy" for r in rows)
    n_subscription_closed = sum(r["outcome"] == "subscription_closed" for r in rows)
    overall = summary.get("overall_status")
    coverage = summary.get("storefront_coverage")
    # Required: actual API/up and at least one active managed storefront, not merely Artisan exit 0.
    # Preserve every existing availability, HTTP, identity-row and failure gate.
    base_passed = (valid and exit_code == 0 and len(api) == 1 and api[0] == 200 and
              summary.get("api_up") == "passed" and summary.get("storefront_maintenance") is False and
              type(active) is int and active > 0 and type(managed) is int and managed > 0 and
              all(v is not None for v in counts.values()) and
              len(rows) == len(seen) == n_home == n_status == n_info == managed and
              counts["healthy_hosts"] == n_healthy and
              all(counts[k] == 0 for k in ("failed_hosts", "deadline_unchecked_hosts",
                  "active_without_domains", "active_without_eligible_managed_host", "invalid_registered_domains",
                  "maintenance_hosts", "closed_hosts")) and
              isinstance(overall, str) and overall in ALLOWED_OVERALL and
              isinstance(coverage, str) and coverage in ALLOWED_COVERAGE)
    if schema == 1:
        passed = (base_passed and n_healthy == managed and
                  counts["active_with_healthy_managed_host"] == active and
                  counts["active_without_healthy_managed_host"] == 0)
    else:
        # Artisan independently checked tenant identity, both API responses and
        # the current central entitlement. Only its verified subscription_closed
        # outcome with all 3 HTTP 200s is an allowed non-selling storefront.
        # No closure is counted as healthy. Disallow inconsistent mixed-policy
        # aliases or an active tenant without a verified managed host.
        passed = (base_passed and
                  summary.get("merchant_auth_gate") == "passed" and
                  summary.get("platform_auth_gate") == "passed" and
                  n_healthy + n_subscription_closed == managed and
                  counts["subscription_closed_hosts"] == n_subscription_closed and
                  counts["active_with_verified_managed_host"] == active and
                  counts["active_without_verified_managed_host"] == 0 and
                  counts["active_with_mixed_sale_policy_managed_hosts"] == 0 and
                  counts["active_with_subscription_closed_only_managed_host"] == counts["active_without_healthy_managed_host"] and
                  counts["active_with_healthy_managed_host"] + counts["active_with_subscription_closed_only_managed_host"] == active and
                  counts["active_with_healthy_managed_host"] <= n_healthy and
                  counts["active_with_subscription_closed_only_managed_host"] <= n_subscription_closed and
                  (counts["active_with_healthy_managed_host"] > 0) == (n_healthy > 0) and
                  (counts["active_with_subscription_closed_only_managed_host"] > 0) == (n_subscription_closed > 0) and
                  (n_subscription_closed == 0 or
                   (coverage == "incomplete" and overall == "required_probes_passed_with_incomplete_coverage")))
    result = {
        "schema": schema, "required_scope_status": "passed" if passed else "failed",
        "api_up_http": api[0] if len(api) == 1 else None,
        **counts, "observed_storefront_rows": len(rows), "unique_storefront_rows": len(seen),
        "homepage_http_200": n_home, "storefront_status_http_200": n_status, "shop_info_http_200": n_info,
        "healthy_rows": n_healthy,
        "artisan_overall_status": overall if isinstance(overall, str) and overall in ALLOWED_OVERALL | {"failed"} else "unverified",
        "storefront_coverage": coverage if isinstance(coverage, str) and coverage in ALLOWED_COVERAGE else "unverified",
        "artisan_exit": exit_code,
    }
    if schema == 2:
        result["subscription_closed_rows"] = n_subscription_closed
        result["verified_rows"] = n_healthy + n_subscription_closed
        result["verified_hosts"] = (counts["healthy_hosts"] + counts["subscription_closed_hosts"]
                                    if counts["healthy_hosts"] is not None and counts["subscription_closed_hosts"] is not None else None)
    return passed, rows, result

def emit(result):
    print("HEALTH_CI_RESULT " + json.dumps(result, separators=(",", ":"), sort_keys=True), flush=True)

def main():
    if len(sys.argv) != 1 or os.geteuid() != pwd.getpwnam("www-data").pw_uid:
        emit({"schema":1,"required_scope_status":"failed","reason":"invalid_invocation"})
        return 126
    import fcntl
    fd = None
    start = time.monotonic()
    try:
        fd = os.open(LOCK, os.O_RDWR | os.O_NOFOLLOW)
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            emit({"schema":1,"required_scope_status":"failed","reason":"probe_already_running"})
            return 75
        env = {"PATH":"/usr/bin:/bin","LANG":"C.UTF-8","HOME":"/var/www"}
        proc = subprocess.run(["/usr/bin/php", APP + "/artisan", "tenantify:health-check", "--no-interaction"],
                              cwd=APP, env=env, stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                              stderr=subprocess.PIPE, timeout=360, check=False)
        passed, rows, result = parse(proc.stdout.decode("utf-8", "replace"), proc.returncode)
        for row in rows:
            print("HEALTH_CI_ROW " + json.dumps(row, separators=(",", ":"), sort_keys=True), flush=True)
        result["duration_ms"] = round((time.monotonic() - start) * 1000)
        emit(result)
        return 0 if passed else 1
    except subprocess.TimeoutExpired:
        emit({"schema":1,"required_scope_status":"failed","reason":"probe_timeout"})
        return 124
    except (OSError, ValueError, TypeError, KeyError):
        emit({"schema":1,"required_scope_status":"failed","reason":"probe_internal_error"})
        return 1
    finally:
        if fd is not None:
            os.close(fd)

if __name__ == "__main__":
    sys.exit(main())
