#!/usr/bin/env python3
"""
DATN semantic-search load harness (isolated, read-only, loopback-only).

Live mode sends GET requests only against an explicitly supplied loopback
Laravel fixture server. It never calls POST/PUT/PATCH/DELETE and never targets
a non-loopback host. It measures latency and concurrency for search, product
API, cart read, and checkout-availability GET probes without live writes.

Offline self-check mode validates fixtures, safety guards, percentile math,
request planning, and the concurrent client against a synthetic loopback HTTP
stub. Self-check numbers are synthetic harness diagnostics, not benchmark
results for the real application or embedding model.
"""

from __future__ import annotations

import argparse
import concurrent.futures
import http.client
import http.server
import ipaddress
import json
import math
import os
import re
import sqlite3
import ssl
import statistics
import subprocess
import sys
import threading
import time
import urllib.parse
from pathlib import Path
from typing import Any

SCRIPT_DIR = Path(__file__).resolve().parent
DEFAULT_QUERIES = SCRIPT_DIR / "fixtures" / "queries.json"
DEFAULT_PRODUCTS = SCRIPT_DIR / "fixtures" / "products.json"

ALLOWED_ENDPOINTS = {
    "search": "/api/products",
    "product": "/api/products",
    "cart": "/api/cart",
    "checkout": "/api/checkout/sepay-bank-hub",
}
ALLOWED_QUERY_KEYS = {"search", "per_page", "sort", "category_id"}
ALLOWED_METHODS = {"GET"}
LOOPBACK_HOSTS = {"localhost", "127.0.0.1", "::1"}


def validate_base_url(raw: str) -> urllib.parse.SplitResult:
    parsed = urllib.parse.urlsplit(raw.strip())
    if parsed.scheme not in {"http", "https"}:
        raise ValueError("base URL must use http or https")
    if parsed.username is not None or parsed.password is not None:
        raise ValueError("base URL must not include credentials")
    host = parsed.hostname
    if not host:
        raise ValueError("base URL must include a host")
    host_lower = host.lower()
    is_loopback = host_lower in LOOPBACK_HOSTS
    if not is_loopback:
        try:
            is_loopback = ipaddress.ip_address(host_lower).is_loopback
        except ValueError:
            is_loopback = False
    if not is_loopback:
        raise ValueError("base URL host must be loopback (localhost, 127.0.0.1/8, ::1)")
    if parsed.fragment:
        raise ValueError("base URL must not contain a fragment")
    return parsed


def validate_read_only_request(method: str, path: str) -> str:
    method_upper = method.upper()
    if method_upper not in ALLOWED_METHODS:
        raise ValueError(f"read-only harness refuses HTTP method {method_upper}")
    parsed = urllib.parse.urlsplit(path)
    if parsed.scheme or parsed.netloc:
        raise ValueError("request path must be relative")
    paths = {"/api/products", "/api/cart", "/api/checkout/sepay-bank-hub"}
    if parsed.path not in paths:
        raise ValueError(f"path {parsed.path} is not in the read-only allowlist")
    query = urllib.parse.parse_qs(parsed.query, keep_blank_values=True)
    for key in query:
        if key not in ALLOWED_QUERY_KEYS:
            raise ValueError(f"query parameter {key} is not allowlisted")
    return path


def build_endpoint_path(
    endpoint: str,
    query: str | None = None,
    per_page: int = 12,
) -> str:
    if endpoint not in ALLOWED_ENDPOINTS:
        raise ValueError(f"unknown endpoint {endpoint}")
    base = ALLOWED_ENDPOINTS[endpoint]
    params: dict[str, Any] = {}
    if endpoint == "search":
        if not query:
            raise ValueError("search requests require a query")
        params["search"] = query
        params["sort"] = "relevance"
        params["per_page"] = per_page
    elif endpoint == "product":
        params["per_page"] = per_page
    path = base
    if params:
        path = f"{base}?{urllib.parse.urlencode(params)}"
    return validate_read_only_request("GET", path)


def percentile_nearest_rank(sorted_values: list[float], percentile: float) -> float | None:
    if not sorted_values:
        return None
    if percentile <= 0:
        return sorted_values[0]
    if percentile >= 100:
        return sorted_values[-1]
    rank = math.ceil((percentile / 100.0) * len(sorted_values))
    index = min(len(sorted_values) - 1, max(0, rank - 1))
    return sorted_values[index]


def summarize_latencies(values: list[float]) -> dict[str, Any]:
    if not values:
        return {
            "count": 0,
            "avg_ms": None,
            "p50_ms": None,
            "p95_ms": None,
            "p99_ms": None,
            "max_ms": None,
            "min_ms": None,
        }
    ordered = sorted(values)
    return {
        "count": len(ordered),
        "avg_ms": round(statistics.fmean(ordered), 3),
        "p50_ms": round(percentile_nearest_rank(ordered, 50) or 0.0, 3),
        "p95_ms": round(percentile_nearest_rank(ordered, 95) or 0.0, 3),
        "p99_ms": round(percentile_nearest_rank(ordered, 99) or 0.0, 3),
        "max_ms": round(ordered[-1], 3),
        "min_ms": round(ordered[0], 3),
    }


def build_cycle(weights: dict[str, int]) -> list[str]:
    order = ["search", "product", "cart", "checkout"]
    remaining = {key: max(0, int(weights.get(key, 0))) for key in order}
    cycle: list[str] = []
    while any(value > 0 for value in remaining.values()):
        for endpoint in order:
            if remaining[endpoint] > 0:
                cycle.append(endpoint)
                remaining[endpoint] -= 1
    return cycle


def build_user_plan(
    endpoint_cycle: list[str],
    requests_per_user: int,
    query_count: int,
    user_index: int,
) -> list[tuple[str, str | None]]:
    if not endpoint_cycle or query_count <= 0 or requests_per_user <= 0:
        return []
    plan: list[tuple[str, str | None]] = []
    query_index = (user_index * max(1, requests_per_user)) % query_count
    for index in range(requests_per_user):
        endpoint = endpoint_cycle[index % len(endpoint_cycle)]
        query = f"__QUERY_{query_index % query_count}__" if endpoint == "search" else None
        if endpoint == "search":
            query_index += 1
        plan.append((endpoint, query))
    return plan


def load_fixtures(
    queries_path: Path = DEFAULT_QUERIES,
    products_path: Path = DEFAULT_PRODUCTS,
) -> tuple[list[dict[str, Any]], dict[str, Any]]:
    products_raw = json.loads(products_path.read_text(encoding="utf-8"))
    queries_doc = json.loads(queries_path.read_text(encoding="utf-8"))
    if not isinstance(products_raw, list):
        raise ValueError("products fixture must be a JSON array")
    return products_raw, queries_doc


def validate_fixtures() -> dict[str, Any]:
    products, queries_doc = load_fixtures()
    expected_groups = [
        "vi_diacritics",
        "vi_no_diacritics",
        "en",
        "vi_en_mix",
        "use_case",
        "exact_name",
        "sku",
        "irrelevant",
        "typo",
    ]
    groups = queries_doc.get("groups")
    if groups != expected_groups:
        raise ValueError(f"query groups must be exactly {expected_groups}")
    queries = queries_doc.get("queries")
    if not isinstance(queries, list) or len(queries) < 50:
        raise ValueError("queries fixture must contain at least 50 labeled queries")

    product_ids = []
    active_ids = set()
    sku_by_id: dict[int, str] = {}
    slug_by_id: dict[int, str] = {}
    for product in products:
        pid = int(product["id"])
        product_ids.append(pid)
        if product.get("is_active", True):
            active_ids.add(pid)
        sku_by_id[pid] = str(product["sku"]).strip().lower()
        slug_by_id[pid] = str(product["slug"])
        if not product.get("name") or not product.get("category", {}).get("slug"):
            raise ValueError(f"incomplete product fixture {pid}")
    if len(set(product_ids)) != len(product_ids):
        raise ValueError("product ids must be unique")
    if len(active_ids) < 30:
        raise ValueError("fixtures must expose at least 30 active synthetic products")
    inactive_ids = set(product_ids) - active_ids
    if not inactive_ids:
        raise ValueError("fixtures must include at least one inactive product guard")

    seen_query_ids: set[str] = set()
    seen_queries: set[tuple[str, str]] = set()
    group_counts = {group: 0 for group in expected_groups}
    semantic_uses = 0
    rank_guards = 0
    for query in queries:
        qid = str(query["id"])
        group = query["group"]
        text = str(query["query"]).strip()
        expected_ids = [int(value) for value in query.get("expected_ids", [])]
        if qid in seen_query_ids:
            raise ValueError(f"duplicate query id {qid}")
        if not text:
            raise ValueError(f"empty query text for {qid}")
        if group not in group_counts:
            raise ValueError(f"unknown group {group} for {qid}")
        if (group, text) in seen_queries:
            raise ValueError(f"duplicate query text in group {group}: {text}")
        seen_query_ids.add(qid)
        seen_queries.add((group, text))
        group_counts[group] += 1
        for pid in expected_ids:
            if pid not in product_ids:
                raise ValueError(f"{qid} expects unknown product id {pid}")
            if pid in inactive_ids:
                raise ValueError(f"{qid} expects inactive product id {pid}")
        if group == "irrelevant" and expected_ids:
            raise ValueError(f"irrelevant query {qid} must not expect products")
        if group != "irrelevant" and not expected_ids:
            raise ValueError(f"non-irrelevant query {qid} must have expected products")
        if bool(query.get("semantic_use")):
            semantic_uses += 1
        rank_guard = query.get("rank_guard")
        if rank_guard:
            above = int(rank_guard["above_id"])
            below = int(rank_guard["below_id"])
            if above not in active_ids or below not in active_ids or above == below:
                raise ValueError(f"invalid rank_guard on {qid}")
            rank_guards += 1

    required_examples = {
        "Dụng cụ rán trứng",
        "Đồ dùng mang nước đi học",
        "Tôi muốn uống sinh tố",
        "Quà tặng tân gia",
        "Đồ dùng nấu cơm",
        "chao chong dinh",
        "wireless headphones",
        "tai nghe wireless",
        "iphone 15",
    }
    query_texts = {str(query["query"]) for query in queries}
    missing = sorted(required_examples - query_texts)
    if missing:
        raise ValueError(f"fixtures missing plan example queries: {missing}")

    exact_sku_queries = [
        query
        for query in queries
        if query["group"] == "sku"
        and str(query["query"]).lower() in sku_by_id.values()
    ]
    if len(exact_sku_queries) < 3:
        raise ValueError("fixtures need multiple exact SKU queries")
    if not any(query["group"] == "use_case" and query.get("semantic_use") for query in queries):
        raise ValueError("fixtures need semantic use-case queries")

    return {
        "products_total": len(products),
        "products_active": len(active_ids),
        "products_inactive_guard": len(inactive_ids),
        "queries_total": len(queries),
        "group_counts": group_counts,
        "semantic_use_queries": semantic_uses,
        "rank_guard_queries": rank_guards,
        "exact_sku_queries": len(exact_sku_queries),
        "sample_active_slugs": [slug_by_id[pid] for pid in sorted(active_ids)[:5]],
    }


def score_rankings(
    queries: list[dict[str, Any]],
    rankings: dict[str, list[int]],
) -> dict[str, Any]:
    """
    Score labeled rankings. rankings maps query id -> ordered product ids.
    Irrelevant (expected_ids=[]) queries are scored separately and excluded
    from Top-1, Recall@5, and MRR averages.
    """
    relevant_queries = [q for q in queries if q.get("expected_ids")]
    irrelevant_queries = [q for q in queries if not q.get("expected_ids")]
    groups = sorted({q["group"] for q in queries})

    def aggregate(subset: list[dict[str, Any]]) -> dict[str, Any]:
        if not subset:
            return {
                "query_count": 0,
                "top1": None,
                "recall_at_5": None,
                "mrr": None,
            }
        top1_hits = 0
        recall_sum = 0.0
        reciprocal_sum = 0.0
        for query in subset:
            expected = [int(value) for value in query["expected_ids"]]
            returned = [int(value) for value in rankings.get(query["id"], [])]
            top = returned[:5]
            if returned and returned[0] in expected:
                top1_hits += 1
            hits_at_5 = sum(1 for pid in expected if pid in top)
            recall_sum += hits_at_5 / len(expected)
            first_rank = next(
                (index + 1 for index, pid in enumerate(returned) if pid in expected),
                None,
            )
            reciprocal_sum += (1.0 / first_rank) if first_rank else 0.0
        count = len(subset)
        return {
            "query_count": count,
            "top1": round(top1_hits / count, 4),
            "recall_at_5": round(recall_sum / count, 4),
            "mrr": round(reciprocal_sum / count, 4),
        }

    per_group: dict[str, Any] = {}
    for group in groups:
        group_relevant = [q for q in relevant_queries if q["group"] == group]
        group_irrelevant = [q for q in irrelevant_queries if q["group"] == group]
        if group_relevant:
            per_group[group] = aggregate(group_relevant)
        elif group_irrelevant:
            false_positives = 0
            for query in group_irrelevant:
                if rankings.get(query["id"], []):
                    false_positives += 1
            per_group[group] = {
                "query_count": len(group_irrelevant),
                "no_answer_false_positive_rate": round(false_positives / len(group_irrelevant), 4),
            }
        else:
            per_group[group] = {"query_count": 0}

    no_answer_false_positives = sum(
        1 for query in irrelevant_queries if rankings.get(query["id"], [])
    )

    rank_guard_checked = 0
    rank_guard_passed = 0
    for query in queries:
        guard = query.get("rank_guard")
        if not guard:
            continue
        returned = [int(value) for value in rankings.get(query["id"], [])]
        above = int(guard["above_id"])
        below = int(guard["below_id"])
        if above not in returned and below not in returned:
            continue
        rank_guard_checked += 1
        if above in returned and (below not in returned or returned.index(above) < returned.index(below)):
            rank_guard_passed += 1

    return {
        "overall": aggregate(relevant_queries),
        "per_group": per_group,
        "no_answer_queries": len(irrelevant_queries),
        "no_answer_false_positive_rate": round(
            no_answer_false_positives / len(irrelevant_queries), 4
        )
        if irrelevant_queries
        else None,
        "rank_guard_checked": rank_guard_checked,
        "rank_guard_passed": rank_guard_passed,
    }


def sample_process(pid: int) -> dict[str, Any]:
    """Best-effort process CPU-time/RSS sample; never invents values."""
    try:
        if sys.platform.startswith("linux"):
            stat_text = Path(f"/proc/{pid}/stat").read_text(encoding="utf-8")
            after_comm = stat_text.rsplit(")", 1)[1].strip().split()
            utime = int(after_comm[11])
            stime = int(after_comm[12])
            ticks = os.sysconf("SC_CLK_TCK")
            cpu_seconds = (utime + stime) / float(ticks)
            rss_kb = 0
            for line in Path(f"/proc/{pid}/status").read_text(encoding="utf-8").splitlines():
                if line.startswith("VmRSS:"):
                    rss_kb = int(line.split()[1])
                    break
            return {
                "available": True,
                "cpu_seconds": cpu_seconds,
                "rss_mb": round(rss_kb / 1024.0, 3),
            }
        if os.name == "nt":
            command = (
                f"$p=Get-Process -Id {int(pid)} -ErrorAction Stop; "
                "[Console]::WriteLine(('{0}|{1}' -f $p.TotalProcessorTime.TotalSeconds, $p.WorkingSet64))"
            )
            output = subprocess.check_output(
                ["powershell", "-NoProfile", "-Command", command],
                text=True,
                timeout=8,
                stderr=subprocess.DEVNULL,
            ).strip()
            cpu_text, rss_text = output.split("|", 1)
            return {
                "available": True,
                "cpu_seconds": float(cpu_text),
                "rss_mb": round(float(rss_text) / (1024.0 * 1024.0), 3),
            }
    except Exception as exc:  # pragma: no cover - OS-specific fallback
        return {"available": False, "reason": str(exc)}
    return {"available": False, "reason": "unsupported platform for server PID sampling"}


def process_delta(
    before: dict[str, Any],
    after: dict[str, Any],
    elapsed_seconds: float,
) -> dict[str, Any]:
    if not before.get("available") or not after.get("available") or elapsed_seconds <= 0:
        return {
            "available": False,
            "cpu_avg_pct": None,
            "rss_mb_start": before.get("rss_mb") if before.get("available") else None,
            "rss_mb_end": after.get("rss_mb") if after.get("available") else None,
            "rss_mb_max_observed": None,
            "reason": before.get("reason") or after.get("reason") or "sampling unavailable",
        }
    cpu_delta = max(0.0, float(after["cpu_seconds"]) - float(before["cpu_seconds"]))
    return {
        "available": True,
        "cpu_avg_pct": round(cpu_delta / elapsed_seconds * 100.0, 3),
        "rss_mb_start": before.get("rss_mb"),
        "rss_mb_end": after.get("rss_mb"),
        "rss_mb_max_observed": max(float(before.get("rss_mb", 0.0)), float(after.get("rss_mb", 0.0))),
    }


def count_queue_backlog(db_path: str | None, table: str = "jobs") -> dict[str, Any]:
    if not db_path:
        return {"available": False, "reason": "queue DB path not supplied"}
    if not re.match(r"^[A-Za-z_][A-Za-z0-9_]*$", table):
        return {"available": False, "reason": "invalid queue table name"}
    resolved = Path(db_path).resolve()
    if not resolved.is_file():
        return {"available": False, "reason": f"queue DB file not found: {resolved}"}
    try:
        uri = "file:" + urllib.parse.quote(str(resolved).replace("\\", "/")) + "?mode=ro"
        connection = sqlite3.connect(uri, uri=True, timeout=2)
        try:
            value = connection.execute(f"SELECT COUNT(*) FROM {table}").fetchone()[0]
        finally:
            connection.close()
        return {"available": True, "table": table, "count": int(value)}
    except Exception as exc:
        return {"available": False, "reason": str(exc)}


def extract_response_observability(
    endpoint: str,
    headers: dict[str, str],
    body: bytes,
) -> dict[str, Any]:
    if endpoint != "search":
        return {}

    result: dict[str, Any] = {}
    normalized_headers = {
        str(key).lower(): str(value).strip()
        for key, value in (headers or {}).items()
    }

    test_cache = normalized_headers.get("x-test-search-cache", "").lower()
    if test_cache in {"hit", "miss"}:
        result["test_cache"] = test_cache

    test_mode = normalized_headers.get("x-test-search-mode", "").lower()
    if test_mode in {"semantic", "fallback", "keyword"}:
        result["test_mode"] = test_mode

    cache_header = normalized_headers.get("x-cache", "").upper()
    if cache_header:
        if "HIT" in cache_header:
            result["cache_hit"] = True
        elif "MISS" in cache_header:
            result["cache_hit"] = False

    if body:
        try:
            payload = json.loads(body.decode("utf-8"))
            meta = payload.get("meta") if isinstance(payload, dict) else None
            if isinstance(meta, dict):
                for key in ("semantic_used", "cache_hit", "cached"):
                    if key in meta and isinstance(meta[key], bool):
                        result[key] = meta[key]
        except Exception:
            pass
    return result


def summarize_observability(results: list[dict[str, Any]]) -> dict[str, Any]:
    search_observations = [
        item.get("observability", {})
        for item in results
        if item.get("endpoint") == "search" and isinstance(item.get("observability"), dict)
    ]

    cache_fields: dict[str, Any] = {
        "cache_hit_rate": None,
        "cache_hit_samples": 0,
        "cache_hit_counts": None,
        "cache_hit_rate_status": "not_exposed_by_endpoint",
        "cache_hit_source": None,
    }
    test_cache_values = [
        observation["test_cache"]
        for observation in search_observations
        if observation.get("test_cache") in {"hit", "miss"}
    ]
    legacy_cache_flags = [
        observation["cache_hit"]
        for observation in search_observations
        if isinstance(observation.get("cache_hit"), bool)
    ]
    if test_cache_values:
        hits = sum(1 for value in test_cache_values if value == "hit")
        misses = len(test_cache_values) - hits
        cache_fields = {
            "cache_hit_rate": round(hits / len(test_cache_values), 4),
            "cache_hit_samples": len(test_cache_values),
            "cache_hit_counts": {"hit": hits, "miss": misses},
            "cache_hit_rate_status": "observed",
            "cache_hit_source": "X-Test-Search-Cache",
        }
    elif legacy_cache_flags:
        hits = sum(1 for flag in legacy_cache_flags if flag is True)
        misses = len(legacy_cache_flags) - hits
        cache_fields = {
            "cache_hit_rate": round(hits / len(legacy_cache_flags), 4),
            "cache_hit_samples": len(legacy_cache_flags),
            "cache_hit_counts": {"hit": hits, "miss": misses},
            "cache_hit_rate_status": "observed",
            "cache_hit_source": "X-Cache/meta",
        }

    mode_fields: dict[str, Any] = {
        "ai_fallback_rate": None,
        "ai_fallback_samples": 0,
        "ai_fallback_count": 0,
        "ai_fallback_rate_status": "not_exposed_by_endpoint",
        "ai_fallback_source": None,
        "semantic_rate": None,
        "semantic_count": None,
        "keyword_rate": None,
        "keyword_count": None,
        "search_mode_samples": 0,
        "search_mode_counts": None,
        "search_mode_rate_status": "not_exposed_by_endpoint",
        "search_mode_source": None,
    }
    test_mode_values = [
        observation["test_mode"]
        for observation in search_observations
        if observation.get("test_mode") in {"semantic", "fallback", "keyword"}
    ]
    legacy_semantic_flags = [
        observation["semantic_used"]
        for observation in search_observations
        if isinstance(observation.get("semantic_used"), bool)
    ]
    if test_mode_values:
        semantic_count = sum(1 for value in test_mode_values if value == "semantic")
        fallback_count = sum(1 for value in test_mode_values if value == "fallback")
        keyword_count = sum(1 for value in test_mode_values if value == "keyword")
        total = len(test_mode_values)
        mode_fields = {
            "ai_fallback_rate": round(fallback_count / total, 4),
            "ai_fallback_samples": total,
            "ai_fallback_count": fallback_count,
            "ai_fallback_rate_status": "observed",
            "ai_fallback_source": "X-Test-Search-Mode",
            "semantic_rate": round(semantic_count / total, 4),
            "semantic_count": semantic_count,
            "keyword_rate": round(keyword_count / total, 4),
            "keyword_count": keyword_count,
            "search_mode_samples": total,
            "search_mode_counts": {
                "semantic": semantic_count,
                "fallback": fallback_count,
                "keyword": keyword_count,
            },
            "search_mode_rate_status": "observed",
            "search_mode_source": "X-Test-Search-Mode",
        }
    elif legacy_semantic_flags:
        fallback_count = sum(1 for flag in legacy_semantic_flags if flag is False)
        total = len(legacy_semantic_flags)
        mode_fields.update(
            {
                "ai_fallback_rate": round(fallback_count / total, 4),
                "ai_fallback_samples": total,
                "ai_fallback_count": fallback_count,
                "ai_fallback_rate_status": "observed",
                "ai_fallback_source": "meta.semantic_used",
                "search_mode_samples": total,
            }
        )

    return {**cache_fields, **mode_fields}


def run_request(
    parsed_base: urllib.parse.SplitResult,
    path: str,
    headers: dict[str, str],
    timeout: float,
    connection: http.client.HTTPConnection | None,
) -> dict[str, Any]:
    validate_read_only_request("GET", path)
    host = parsed_base.hostname or "127.0.0.1"
    port = parsed_base.port or (443 if parsed_base.scheme == "https" else 80)
    base_path = parsed_base.path.rstrip("/")
    full_path = f"{base_path}{path}"
    started = time.perf_counter()
    try:
        if connection is None:
            if parsed_base.scheme == "https":
                connection = http.client.HTTPSConnection(
                    host,
                    port,
                    timeout=timeout,
                    context=ssl._create_unverified_context(),
                )
            else:
                connection = http.client.HTTPConnection(host, port, timeout=timeout)
        connection.request("GET", full_path, headers=headers)
        response = connection.getresponse()
        body = response.read()
        elapsed_ms = (time.perf_counter() - started) * 1000.0
        response_headers = {key: value for key, value in response.getheaders()}
        return {
            "ok": True,
            "status": response.status,
            "latency_ms": elapsed_ms,
            "body_bytes": len(body),
            "headers": response_headers,
            "body": body,
            "connection": connection,
        }
    except Exception as exc:
        elapsed_ms = (time.perf_counter() - started) * 1000.0
        if connection is not None:
            try:
                connection.close()
            except Exception:
                pass
        return {
            "ok": False,
            "status": 0,
            "latency_ms": elapsed_ms,
            "error": str(exc),
            "connection": None,
        }


def execute_level(
    parsed_base: urllib.parse.SplitResult,
    queries: list[str],
    level: int,
    requests_per_user: int,
    endpoint_cycle: list[str],
    headers: dict[str, str],
    timeout: float,
    server_pid: int | None,
    queue_db: str | None,
    queue_table: str,
) -> dict[str, Any]:
    if endpoint_cycle and "search" not in endpoint_cycle:
        raise ValueError("endpoint cycle must include search")
    queue_before = count_queue_backlog(queue_db, queue_table) if queue_db else None
    process_before = sample_process(server_pid) if server_pid else {"available": False, "reason": "server-pid not supplied"}
    started = time.perf_counter()

    def virtual_user(user_index: int) -> list[dict[str, Any]]:
        connection: http.client.HTTPConnection | None = None
        results: list[dict[str, Any]] = []
        query_cursor = (user_index * max(1, requests_per_user)) % len(queries)
        for index in range(requests_per_user):
            endpoint = endpoint_cycle[index % len(endpoint_cycle)]
            query = None
            if endpoint == "search":
                query = queries[query_cursor % len(queries)]
                query_cursor += 1
            path = build_endpoint_path(endpoint, query=query)
            had_reused_connection = connection is not None
            response = run_request(parsed_base, path, headers, timeout, connection)
            if not response["ok"] and had_reused_connection:
                response = run_request(parsed_base, path, headers, timeout, None)
            connection = response.get("connection")
            results.append(
                {
                    "endpoint": endpoint,
                    "latency_ms": response["latency_ms"],
                    "status": response["status"],
                    "ok": response["ok"],
                    "error": response.get("error"),
                    "observability": extract_response_observability(
                        endpoint,
                        response.get("headers", {}),
                        response.get("body", b""),
                    ),
                }
            )
        if connection is not None:
            try:
                connection.close()
            except Exception:
                pass
        return results

    all_results: list[dict[str, Any]] = []
    with concurrent.futures.ThreadPoolExecutor(max_workers=level) as executor:
        futures = [executor.submit(virtual_user, index) for index in range(level)]
        for future in concurrent.futures.as_completed(futures):
            all_results.extend(future.result())
    elapsed = max(0.000001, time.perf_counter() - started)
    queue_after = count_queue_backlog(queue_db, queue_table) if queue_db else None
    process_after = sample_process(server_pid) if server_pid else {"available": False, "reason": "server-pid not supplied"}

    per_endpoint: dict[str, Any] = {}
    endpoint_names = sorted({item["endpoint"] for item in all_results})
    for endpoint in endpoint_names:
        subset = [item for item in all_results if item["endpoint"] == endpoint]
        latencies = [item["latency_ms"] for item in subset]
        status_counts: dict[str, int] = {}
        for item in subset:
            status_key = str(item["status"])
            status_counts[status_key] = status_counts.get(status_key, 0) + 1
        success_count = sum(1 for item in subset if item["ok"] and 200 <= item["status"] < 300)
        per_endpoint[endpoint] = {
            "requests": len(subset),
            "success": success_count,
            "errors": len(subset) - success_count,
            "success_rate": round(success_count / len(subset), 4) if subset else None,
            "status_counts": status_counts,
            **summarize_latencies(latencies),
        }

    overall_latencies = [item["latency_ms"] for item in all_results]
    overall_success = sum(1 for item in all_results if item["ok"] and 200 <= item["status"] < 300)
    server_process = process_delta(process_before, process_after, elapsed)
    latency_stats = summarize_latencies(overall_latencies)

    return {
        "concurrency": level,
        "requests_per_user": requests_per_user,
        "total_requests": len(all_results),
        "duration_s": round(elapsed, 4),
        "throughput_rps": round(len(all_results) / elapsed, 3),
        "success": overall_success,
        "errors": len(all_results) - overall_success,
        "status_counts": {
            str(status): sum(1 for item in all_results if item["status"] == status)
            for status in sorted({item["status"] for item in all_results})
        },
        "latency": latency_stats,
        "per_endpoint": per_endpoint,
        "server_process": server_process,
        "queue_backlog": {
            "available": bool(
                queue_before and queue_before.get("available") and queue_after and queue_after.get("available")
            ),
            "before": queue_before.get("count") if queue_before and queue_before.get("available") else None,
            "after": queue_after.get("count") if queue_after and queue_after.get("available") else None,
            "delta": (
                queue_after["count"] - queue_before["count"]
                if queue_before and queue_after and queue_before.get("available") and queue_after.get("available")
                else None
            ),
            "reason": (queue_before or {}).get("reason"),
        },
        "observability": summarize_observability(all_results),
    }


def make_headers(
    tenant_host: str | None,
    cart_session: str | None,
    query_mode: str = "cycle",
) -> dict[str, str]:
    headers = {
        "Accept": "application/json",
        "User-Agent": "DATN-search-load-harness/1.0 (isolated-loopback)",
    }
    if tenant_host:
        headers["X-Tenant-Host"] = tenant_host
    if cart_session:
        headers["X-Cart-Session"] = cart_session
    return headers


def run_harness(
    base_url: str,
    queries: list[str],
    levels: list[int],
    requests_per_user: int,
    include_cart: bool,
    scenario: str,
    tenant_host: str | None,
    cart_session: str | None,
    server_pid: int | None,
    queue_db: str | None,
    queue_table: str,
    timeout: float,
) -> dict[str, Any]:
    parsed = validate_base_url(base_url)
    cart_enabled = bool(include_cart and cart_session)
    if scenario == "search":
        weights = {"search": 1}
    else:
        weights = {"search": 5, "product": 2, "cart": 1 if cart_enabled else 0, "checkout": 2}
    cycle = build_cycle(weights)
    headers = make_headers(tenant_host, cart_session if cart_enabled else None)

    levels_result = []
    for level in levels:
        levels_result.append(
            execute_level(
                parsed,
                queries,
                level,
                requests_per_user,
                cycle,
                headers,
                timeout,
                server_pid,
                queue_db,
                queue_table,
            )
        )

    return {
        "harness": "datn-search-load-harness",
        "mode": "isolated_loopback_read_only",
        "base_url": f"{parsed.scheme}://{parsed.netloc}",
        "scenario": scenario,
        "levels": levels,
        "requests_per_user": requests_per_user,
        "endpoint_cycle": cycle,
        "cart_probe": "enabled" if cart_enabled else (
            "skipped_no_existing_session" if include_cart else "disabled"
        ),
        "safety": {
            "loopback_only": True,
            "methods": ["GET"],
            "allowed_paths": sorted(set(ALLOWED_ENDPOINTS.values())),
            "live_writes": False,
        },
        "limits": [
            "cache_hit_rate and ai_fallback_rate are null unless search responses expose X-Test-Search-Cache/X-Test-Search-Mode (isolated testing environment) or X-Cache/meta.semantic_used; headers are ignored for non-search endpoints and never inferred.",
            "Cart probe requires --cart-session pointing to an already-existing cart in the isolated fixture; GET /api/cart otherwise creates a cart row, so it is skipped without a session.",
            "Checkout impact uses GET /api/checkout/sepay-bank-hub availability (read-only); POST /api/checkout and /api/checkout/quote are refused because they persist data.",
            "CPU/RAM sampling requires --server-pid for the single server process; on multi-worker servers pass an external monitor. Samples are taken at start/end only.",
            "Queue backlog is measured only when --queue-db points to an isolated SQLite queue database with a jobs table.",
            "Latency is measured client-side over loopback; network latency is excluded and concurrency is process/thread-based.",
        ],
        "results": levels_result,
        "synthetic_self_check": False,
    }


class QuietSelfCheckServer(http.server.ThreadingHTTPServer):
    def handle_error(self, request: Any, client_address: Any) -> None:
        if isinstance(sys.exc_info()[1], ConnectionResetError):
            return
        super().handle_error(request, client_address)


class SelfCheckHandler(http.server.BaseHTTPRequestHandler):
    """Synthetic loopback stub used only by --self-check."""

    protocol_version = "HTTP/1.1"

    def log_message(self, format: str, *args: Any) -> None:  # noqa: A002
        return

    def do_GET(self) -> None:  # noqa: N802
        parsed = urllib.parse.urlsplit(self.path)
        if parsed.path not in {"/api/products", "/api/cart", "/api/checkout/sepay-bank-hub"}:
            self.send_response(404)
            self.end_headers()
            return
        if parsed.path == "/api/products":
            query = urllib.parse.parse_qs(parsed.query)
            payload = {
                "data": [
                    {"id": 1, "name": "Self-check synthetic product", "search": query.get("search", [None])[0]}
                ],
                "meta": {"self_check_synthetic": True},
            }
        elif parsed.path == "/api/cart":
            payload = {"data": {"items": []}, "meta": {"self_check_synthetic": True}}
        else:
            payload = {"data": {"available": False}, "meta": {"self_check_synthetic": True}}
        body = json.dumps(payload).encode("utf-8")
        time.sleep(0.002)
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        if parsed.path == "/api/products":
            self.send_header("X-Test-Search-Cache", "miss")
            self.send_header("X-Test-Search-Mode", "keyword")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self) -> None:  # noqa: N802
        self.send_response(405)
        self.end_headers()


def run_self_check() -> dict[str, Any]:
    fixture_report = validate_fixtures()

    # Deterministic scoring math self-check (synthetic IDs only, not model output).
    synthetic_queries = [
        {"id": "S1", "group": "exact", "expected_ids": [1]},
        {"id": "S2", "group": "exact", "expected_ids": [2, 3]},
        {"id": "S3", "group": "irrelevant", "expected_ids": []},
        {"id": "S4", "group": "guard", "expected_ids": [4], "rank_guard": {"above_id": 4, "below_id": 5}},
    ]
    synthetic_rankings = {
        "S1": [1, 9],
        "S2": [7, 2],
        "S3": [8],
        "S4": [5, 4],
    }
    scored = score_rankings(synthetic_queries, synthetic_rankings)
    assert scored["overall"]["top1"] == 0.3333, scored
    assert scored["overall"]["recall_at_5"] == 0.8333, scored
    assert scored["overall"]["mrr"] == 0.6667, scored
    assert scored["no_answer_false_positive_rate"] == 1.0, scored
    assert scored["rank_guard_checked"] == 1 and scored["rank_guard_passed"] == 0, scored

    latencies = [10.0, 20.0, 30.0, 40.0, 100.0]
    summary = summarize_latencies(latencies)
    assert summary["p50_ms"] == 30.0, summary
    assert summary["p95_ms"] == 100.0, summary
    assert summary["avg_ms"] == 40.0, summary

    parsed_search = extract_response_observability(
        "search",
        {"X-Test-Search-Cache": " Hit ", "X-Test-Search-Mode": "Fallback"},
        b"",
    )
    assert parsed_search == {"test_cache": "hit", "test_mode": "fallback"}, parsed_search
    assert extract_response_observability(
        "product",
        {"X-Test-Search-Cache": "hit", "X-Test-Search-Mode": "semantic"},
        b"",
    ) == {}
    assert extract_response_observability(
        "search",
        {"X-Test-Search-Cache": "bogus", "X-Test-Search-Mode": "other"},
        b"",
    ) == {}
    assert extract_response_observability("search", {"X-Cache": "HIT"}, b"") == {
        "cache_hit": True
    }

    synthetic_obs = summarize_observability(
        [
            {"endpoint": "search", "observability": {"test_cache": "hit", "test_mode": "semantic"}},
            {"endpoint": "search", "observability": {"test_cache": "miss", "test_mode": "fallback"}},
            {"endpoint": "search", "observability": {"test_cache": "hit", "test_mode": "keyword"}},
            {"endpoint": "product", "observability": {"test_cache": "hit", "test_mode": "semantic"}},
        ]
    )
    assert synthetic_obs["cache_hit_rate"] == 0.6667, synthetic_obs
    assert synthetic_obs["cache_hit_samples"] == 3, synthetic_obs
    assert synthetic_obs["cache_hit_counts"] == {"hit": 2, "miss": 1}, synthetic_obs
    assert synthetic_obs["cache_hit_source"] == "X-Test-Search-Cache", synthetic_obs
    assert synthetic_obs["cache_hit_rate_status"] == "observed", synthetic_obs
    assert synthetic_obs["search_mode_samples"] == 3, synthetic_obs
    assert synthetic_obs["search_mode_counts"] == {
        "semantic": 1,
        "fallback": 1,
        "keyword": 1,
    }, synthetic_obs
    assert synthetic_obs["ai_fallback_rate"] == 0.3333, synthetic_obs
    assert synthetic_obs["ai_fallback_samples"] == 3, synthetic_obs
    assert synthetic_obs["ai_fallback_count"] == 1, synthetic_obs
    assert synthetic_obs["ai_fallback_source"] == "X-Test-Search-Mode", synthetic_obs
    assert synthetic_obs["semantic_rate"] == 0.3333, synthetic_obs
    assert synthetic_obs["semantic_count"] == 1, synthetic_obs
    assert synthetic_obs["keyword_rate"] == 0.3333, synthetic_obs
    assert synthetic_obs["keyword_count"] == 1, synthetic_obs
    assert synthetic_obs["search_mode_source"] == "X-Test-Search-Mode", synthetic_obs
    assert synthetic_obs["search_mode_rate_status"] == "observed", synthetic_obs

    legacy_obs = summarize_observability(
        [
            {"endpoint": "search", "observability": {"cache_hit": True, "semantic_used": True}},
            {"endpoint": "search", "observability": {"cache_hit": False, "semantic_used": False}},
        ]
    )
    assert legacy_obs["cache_hit_rate"] == 0.5, legacy_obs
    assert legacy_obs["cache_hit_samples"] == 2, legacy_obs
    assert legacy_obs["cache_hit_counts"] == {"hit": 1, "miss": 1}, legacy_obs
    assert legacy_obs["cache_hit_source"] == "X-Cache/meta", legacy_obs
    assert legacy_obs["ai_fallback_rate"] == 0.5, legacy_obs
    assert legacy_obs["ai_fallback_samples"] == 2, legacy_obs
    assert legacy_obs["ai_fallback_count"] == 1, legacy_obs
    assert legacy_obs["ai_fallback_source"] == "meta.semantic_used", legacy_obs
    assert legacy_obs["search_mode_counts"] is None, legacy_obs

    empty_obs = summarize_observability([{"endpoint": "search", "observability": {}}])
    assert empty_obs["cache_hit_rate"] is None, empty_obs
    assert empty_obs["cache_hit_samples"] == 0, empty_obs
    assert empty_obs["cache_hit_rate_status"] == "not_exposed_by_endpoint", empty_obs
    assert empty_obs["ai_fallback_rate"] is None, empty_obs
    assert empty_obs["ai_fallback_samples"] == 0, empty_obs
    assert empty_obs["ai_fallback_rate_status"] == "not_exposed_by_endpoint", empty_obs

    for bad_url in (
        "http://10.0.0.1:8000",
        "http://example.com",
        "http://user:pass@127.0.0.1:8000",
        "ftp://127.0.0.1:8000",
    ):
        try:
            validate_base_url(bad_url)
            raise AssertionError(f"expected unsafe base URL to be rejected: {bad_url}")
        except ValueError:
            pass
    for good_url in ("http://127.0.0.1:8000", "http://localhost:8000", "http://[::1]:8000"):
        validate_base_url(good_url)

    for method, path in (
        ("POST", "/api/products"),
        ("GET", "/api/checkout"),
        ("GET", "/api/products?search=chao&evil=1"),
        ("DELETE", "/api/cart"),
    ):
        try:
            validate_read_only_request(method, path)
            raise AssertionError(f"expected unsafe request to be rejected: {method} {path}")
        except ValueError:
            pass
    validate_read_only_request("GET", build_endpoint_path("search", query="chao chong dinh"))
    validate_read_only_request("GET", build_endpoint_path("product"))
    validate_read_only_request("GET", build_endpoint_path("cart"))
    validate_read_only_request("GET", build_endpoint_path("checkout"))

    cycle_with_cart = build_cycle({"search": 5, "product": 2, "cart": 1, "checkout": 2})
    cycle_without_cart = build_cycle({"search": 5, "product": 2, "checkout": 2})
    assert "cart" in cycle_with_cart and cycle_without_cart.count("cart") == 0
    assert set(cycle_with_cart) == {"search", "product", "cart", "checkout"}
    plan = build_user_plan(cycle_with_cart, 10, 60, 0)
    assert len(plan) == 10 and sum(1 for endpoint, _ in plan if endpoint == "search") == 5
    assert all(query is not None for endpoint, query in plan if endpoint == "search")

    # Synthetic concurrency smoke test over a local loopback stub.
    server = QuietSelfCheckServer(("127.0.0.1", 0), SelfCheckHandler)
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    try:
        port = server.server_address[1]
        queries_doc = load_fixtures()[1]
        queries = [query["query"] for query in queries_doc["queries"]][:10]
        synthetic_run = run_harness(
            base_url=f"http://127.0.0.1:{port}",
            queries=queries,
            levels=[1, 5, 10],
            requests_per_user=10,
            include_cart=True,
            scenario="mixed",
            tenant_host="self-check.localhost",
            cart_session="self-check-cart",
            server_pid=None,
            queue_db=None,
            queue_table="jobs",
            timeout=5.0,
        )
        assert len(synthetic_run["results"]) == 3
        for result in synthetic_run["results"]:
            assert result["errors"] == 0, result
            assert result["total_requests"] == result["concurrency"] * 10, result
            assert set(result["per_endpoint"]) == {"search", "product", "cart", "checkout"}, result
            assert result["latency"]["avg_ms"] is not None and result["latency"]["avg_ms"] >= 0
            search_requests = result["per_endpoint"]["search"]["requests"]
            obs = result["observability"]
            assert obs["cache_hit_rate"] == 0.0, obs
            assert obs["cache_hit_samples"] == search_requests, obs
            assert obs["cache_hit_counts"] == {"hit": 0, "miss": search_requests}, obs
            assert obs["cache_hit_source"] == "X-Test-Search-Cache", obs
            assert obs["cache_hit_rate_status"] == "observed", obs
            assert obs["search_mode_samples"] == search_requests, obs
            assert obs["search_mode_counts"] == {
                "semantic": 0,
                "fallback": 0,
                "keyword": search_requests,
            }, obs
            assert obs["ai_fallback_rate"] == 0.0, obs
            assert obs["ai_fallback_samples"] == search_requests, obs
            assert obs["ai_fallback_count"] == 0, obs
            assert obs["ai_fallback_source"] == "X-Test-Search-Mode", obs
            assert obs["semantic_rate"] == 0.0, obs
            assert obs["keyword_rate"] == 1.0, obs
            assert obs["search_mode_source"] == "X-Test-Search-Mode", obs

        no_cart_run = run_harness(
            base_url=f"http://127.0.0.1:{port}",
            queries=queries,
            levels=[1],
            requests_per_user=10,
            include_cart=True,
            scenario="mixed",
            tenant_host="self-check.localhost",
            cart_session=None,
            server_pid=None,
            queue_db=None,
            queue_table="jobs",
            timeout=5.0,
        )
        assert "cart" not in no_cart_run["endpoint_cycle"], no_cart_run
        assert no_cart_run["cart_probe"] == "skipped_no_existing_session", no_cart_run
        assert set(no_cart_run["results"][0]["per_endpoint"]) == {"search", "product", "checkout"}, no_cart_run
        assert no_cart_run["results"][0]["errors"] == 0, no_cart_run
        no_cart_search_requests = no_cart_run["results"][0]["per_endpoint"]["search"]["requests"]
        assert no_cart_run["results"][0]["observability"]["cache_hit_samples"] == no_cart_search_requests, no_cart_run
        assert no_cart_run["results"][0]["observability"]["search_mode_samples"] == no_cart_search_requests, no_cart_run
        synthetic_run["synthetic_self_check"] = True
        synthetic_run["self_check_note"] = (
            "Synthetic loopback stub only; these numbers validate the harness and must never be reported as real app/model measurements."
        )
        self_check_run = synthetic_run
    finally:
        server.shutdown()
        server.server_close()

    return {
        "self_check": "passed",
        "fixtures": fixture_report,
        "checks": {
            "fixture_labels": "passed",
            "scoring_math": "passed",
            "safety_guards": "passed",
            "request_planning": "passed",
            "response_header_observability": "passed",
            "concurrency_synthetic_loopback": "passed",
        },
        "synthetic_self_check_result": self_check_run,
    }


def load_query_texts(path: Path) -> list[str]:
    queries_raw = json.loads(path.read_text(encoding="utf-8"))
    queries = queries_raw.get("queries")
    if not isinstance(queries, list) or not queries:
        raise ValueError("queries fixture has no queries")
    return [str(item["query"]) for item in queries]


def parse_levels(raw: str) -> list[int]:
    levels = []
    for part in raw.split(","):
        value = int(part.strip())
        if value < 1 or value > 100:
            raise ValueError("concurrency levels must be between 1 and 100")
        levels.append(value)
    if not levels:
        raise ValueError("at least one concurrency level is required")
    return levels


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--self-check", action="store_true", help="run offline fixture/safety/harness self-check")
    parser.add_argument("--base-url", help="loopback base URL of isolated fixture server, e.g. http://127.0.0.1:8000")
    parser.add_argument("--queries", default=str(DEFAULT_QUERIES), help="path to queries fixture JSON")
    parser.add_argument("--levels", default="1,5,10", help="comma-separated concurrency levels")
    parser.add_argument("--requests-per-user", type=int, default=20, help="requests per virtual user per level")
    parser.add_argument("--timeout", type=float, default=15.0, help="per-request timeout seconds")
    parser.add_argument("--scenario", choices=["mixed", "search"], default="mixed")
    parser.add_argument("--tenant-host", help="optional X-Tenant-Host header")
    parser.add_argument("--cart-session", help="existing isolated cart session id for GET /api/cart")
    parser.add_argument("--no-cart", action="store_true", help="skip cart GET probe")
    parser.add_argument("--server-pid", type=int, help="server process id for OS CPU/RAM sampling")
    parser.add_argument("--queue-db", help="read-only isolated SQLite queue DB path for backlog count")
    parser.add_argument("--queue-table", default="jobs", help="queue table name in --queue-db")
    parser.add_argument("--json-out", help="write JSON report to this file")
    args = parser.parse_args(argv)

    if args.self_check:
        report = run_self_check()
        output = json.dumps(report, ensure_ascii=False, indent=2)
        if args.json_out:
            Path(args.json_out).write_text(output + "\n", encoding="utf-8")
        print(output)
        return 0

    if not args.base_url:
        parser.error("--base-url is required unless --self-check is used")
    try:
        parsed = validate_base_url(args.base_url)
    except ValueError as exc:
        parser.error(str(exc))
    levels = parse_levels(args.levels)
    if args.requests_per_user < 1 or args.requests_per_user > 10000:
        parser.error("--requests-per-user must be between 1 and 10000")
    queries = load_query_texts(Path(args.queries))
    include_cart = not args.no_cart

    report = run_harness(
        base_url=args.base_url,
        queries=queries,
        levels=levels,
        requests_per_user=args.requests_per_user,
        include_cart=include_cart,
        scenario=args.scenario,
        tenant_host=args.tenant_host,
        cart_session=args.cart_session,
        server_pid=args.server_pid,
        queue_db=args.queue_db,
        queue_table=args.queue_table,
        timeout=args.timeout,
    )
    report["base_url"] = f"{parsed.scheme}://{parsed.netloc}"
    output = json.dumps(report, ensure_ascii=False, indent=2)
    if args.json_out:
        Path(args.json_out).write_text(output + "\n", encoding="utf-8")
    print(output)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
