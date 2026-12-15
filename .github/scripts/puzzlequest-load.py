#!/usr/bin/env python3
"""Disposable fixture read-load harness. Never use production or a port tunnel."""
import argparse
import concurrent.futures
import email.utils
import http.client
import json
import math
import os
import re
import time
from collections import Counter
from pathlib import Path

ROUTES = [
    ("missions", 24), ("activity/recent", 24), ("status", 8),
    ("catalog", 5), ("me", 4), ("collections", 5), ("village", 5),
    ("shop", 4), ("social/live", 4), ("ads/config", 3),
    ("offline-downloads/{world}/status", 3), ("attempts/{attempt}", 3),
    ("ads/requests/{ad}", 3), ("social/challenges/{challenge}", 5),
]
WEIGHTED = [route for route, weight in ROUTES for _ in range(weight)]
KEYS = ("world", "attempt", "ad", "challenge")


def percentile(values, q):
    return round(sorted(values)[max(0, math.ceil(len(values) * q) - 1)], 2) if values else None


def retry_delay(value, now=None):
    if not value:
        return 1
    try:
        seconds = float(value)
        if not math.isfinite(seconds):
            return 1
    except ValueError:
        try:
            seconds = email.utils.parsedate_to_datetime(value).timestamp() - (time.time() if now is None else now)
        except (TypeError, ValueError, OverflowError, AttributeError):
            return 1
    return max(1, seconds)


def fixtures(path):
    data = json.loads(Path(path).read_text(encoding="utf-8"))
    if not isinstance(data, list) or not 1 <= len(data) <= 100:
        raise ValueError("Supply 1..100 disposable player fixtures")
    tokens = set()
    for item in data:
        if not isinstance(item, dict):
            raise ValueError("Invalid fixture")
        token = item.get("token")
        if not isinstance(token, str) or not 1 <= len(token) <= 256 or not re.fullmatch(r"[!-~]+", token) or token in tokens:
            raise ValueError("Each disposable fixture requires a distinct valid bearer")
        tokens.add(token)
        for key in KEYS:
            if not isinstance(item.get(key), str) or not re.fullmatch(r"[A-Za-z0-9_-]{1,100}", item[key]):
                raise ValueError("Missing/invalid disposable fixture identifier: " + key)
    return data


def request(port, fixture, route, modern):
    # Literal loopback only. No DNS, proxy, redirects or arbitrary target URLs.
    conn = http.client.HTTPConnection("127.0.0.1", port, timeout=8)
    headers = {"Accept": "application/json", "Authorization": "Bearer " + fixture["token"]}
    if modern:
        headers.update({"X-PQ-App-Version": "1.2.24+32", "X-PQ-Read-Coordinator": "1",
                        "X-PQ-Background-Read": "1"})
    target = "/api/v1/" + route.format(**{k: fixture[k] for k in KEYS})
    started = time.monotonic()
    try:
        conn.request("GET", target, headers=headers)
        response = conn.getresponse()
        remaining = 16 * 1024 * 1024
        while remaining >= 0:
            chunk = response.read(min(65536, remaining + 1))
            if not chunk:
                break
            remaining -= len(chunk)
        status = response.status if remaining >= 0 else 0
        retry = retry_delay(response.getheader("Retry-After")) if status in (429, 503) else 0
        return status, (time.monotonic() - started) * 1000, retry
    except (OSError, http.client.HTTPException):
        return 0, (time.monotonic() - started) * 1000, 0
    finally:
        conn.close()


def run_client(port, fixture, index, count, rpm, seconds, modern, burst, start):
    interval = 60 * count / rpm
    end = start + seconds
    due = start + (0 if burst else index * 60 / rpm)
    results = []
    slot = index * 17
    backoff = 0
    while due < end:
        time.sleep(max(0, due - time.monotonic()))
        if time.monotonic() >= end:
            break
        route = WEIGHTED[(slot * 37) % len(WEIGHTED)]
        status, elapsed, retry = request(port, fixture, route, modern)
        results.append((route, status, elapsed))
        slot += 1
        if status in (401, 403):
            break
        backoff = min(60, max(1, backoff * 2)) if status in (429, 503, 0) else 0
        # Honor Retry-After; do not retry individual requests or replay missed intervals.
        due = max(due + interval, time.monotonic() + max(retry, backoff))
    return results


def summarize(samples, duration):
    groups = {}
    for route, status, elapsed in samples:
        groups.setdefault(route, []).append((status, elapsed))
    def stats(rows):
        statuses = Counter(str(status) for status, _ in rows)
        times = [elapsed for _, elapsed in rows]
        return {"requests": len(rows), "actual_rpm": round(len(rows) * 60 / duration, 2),
                "error_pct": round(100 * sum(not 200 <= s < 300 for s, _ in rows) / len(rows), 2) if rows else None,
                "p50_ms": percentile(times, .50), "p95_ms": percentile(times, .95),
                "p99_ms": percentile(times, .99), "statuses": dict(statuses)}
    return {"total": stats([(s, t) for _, s, t in samples]),
            "routes": {route: stats(rows) for route, rows in sorted(groups.items())}}


def compare(before, after):
    # Compare completed observations under the same synthetic scenario.
    # A drop in achieved RPM at fixed offered load is not a reduction of
    # avoidable client requests; it can mean degraded server throughput.
    for key in ("target_rpm", "fixture_clients", "client_simulation", "operator_cache_label", "burst"):
        if key not in before or key not in after or before[key] != after[key]:
            raise ValueError("Unmatched workload: " + key)
    a, b = before["duration_seconds"], after["duration_seconds"]
    if a <= 0 or b <= 0 or abs(a - b) / max(a, b) > .05:
        raise ValueError("Durations differ by more than 5%")
    def delta(old, new):
        result = {}
        for key in ("requests", "actual_rpm", "error_pct", "p50_ms", "p95_ms", "p99_ms"):
            x, y = old.get(key), new.get(key)
            result[key] = {"before": x, "after": y,
                           "difference": round(y - x, 2) if x is not None and y is not None else None}
        return result
    routes = {}
    for route in sorted(set(before["routes"]) | set(after["routes"])):
        if route in before["routes"] and route in after["routes"]:
            routes[route] = delta(before["routes"][route], after["routes"][route])
        else:
            routes[route] = {"status": "missing_observation"}
    return {"total": delta(before["total"], after["total"]), "routes": routes,
            "scope": "Synthetic observed throughput/latency comparison; identical fixtures and policy must be operator-confirmed.",
            "avoidable_request_reduction": None, "capacity": None}


def compare_client(before, after):
    # A matched real-client session trace must explicitly classify avoidable
    # background requests; all optional requests are not necessarily avoidable.
    for key in ("workload", "classification"):
        if not isinstance(before.get(key), str) or not before[key].strip() or before[key] != after.get(key):
            raise ValueError("Unmatched trace " + key)
    for report in (before, after):
        for key in ("duration_seconds", "request_count", "optional_requests", "avoidable_background_requests"):
            value = report.get(key)
            if isinstance(value, bool) or not isinstance(value, (int, float)) or not math.isfinite(value) or value < 0:
                raise ValueError("Invalid measured field: " + key)
        if report["duration_seconds"] <= 0 or not 0 <= report["avoidable_background_requests"] <= report["optional_requests"] <= report["request_count"]:
            raise ValueError("Inconsistent trace counts")
    a, b = before["duration_seconds"], after["duration_seconds"]
    if abs(a - b) / max(a, b) > .05:
        raise ValueError("Durations differ by more than 5%")
    old = before["avoidable_background_requests"] * 60 / a
    new = after["avoidable_background_requests"] * 60 / b
    reduction = 100 * (old - new) / old if old else None
    return {"before_avoidable_rpm": round(old, 2), "after_avoidable_rpm": round(new, 2),
            "reduction_pct": round(reduction, 2) if reduction is not None else None,
            "meets_80_pct_target": reduction >= 80 if reduction is not None else None,
            "scope": "Operator-supplied matched real-client traces, not independently verified. No capacity or CPU inference."}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--port", type=int, default=8000)
    parser.add_argument("--fixtures")
    parser.add_argument("--rpm", type=int, choices=(300, 600, 1500), default=300)
    parser.add_argument("--seconds", type=int, default=900)
    parser.add_argument("--client", choices=("legacy", "modern"), default="legacy")
    parser.add_argument("--cache", choices=("cold", "warm"))
    parser.add_argument("--burst", action="store_true")
    parser.add_argument("--prime", action="store_true", help="Preflight every route on each disposable player before timing")
    parser.add_argument("--self-test", action="store_true")
    parser.add_argument("--compare", nargs=2, metavar=("BEFORE", "AFTER"))
    parser.add_argument("--compare-client", nargs=2, metavar=("BEFORE", "AFTER"))
    args = parser.parse_args()
    if sum(bool(x) for x in (args.self_test, args.compare, args.compare_client)) > 1:
        parser.error("Select only one offline mode")
    if args.compare or args.compare_client:
        pair = args.compare or args.compare_client
        before, after = (json.loads(Path(name).read_text(encoding="utf-8")) for name in pair)
        report = compare(before, after) if args.compare else compare_client(before, after)
        print(json.dumps(report, indent=2, sort_keys=True))
        return
    if args.self_test:
        assert percentile([10, 20, 30, 40], .95) == 40
        assert percentile([], .50) is None
        assert retry_delay("90") == 90
        assert retry_delay("nan") == 1
        assert retry_delay("Thu, 01 Jan 1970 00:01:00 GMT", 0) == 60
        assert summarize([("missions", 200, 10), ("missions", 429, 30)], 60)["total"]["error_pct"] == 50
        assert len(WEIGHTED) == 100
        trace = {"workload": "fixture", "classification": "matched", "duration_seconds": 60,
                 "request_count": 100, "optional_requests": 90, "avoidable_background_requests": 50}
        result = compare_client(trace, {**trace, "avoidable_background_requests": 10})
        assert result["reduction_pct"] == 80 and result["meets_80_pct_target"]
        assert compare_client({**trace, "avoidable_background_requests": 0}, trace)["reduction_pct"] is None
        print("Workload accounting self-test passed; no traffic generated")
        return
    if os.environ.get("PQ_ISOLATED_FIXTURE_ONLY") != "YES" or not args.fixtures or not args.cache:
        parser.error("Require PQ_ISOLATED_FIXTURE_ONLY=YES, disposable --fixtures and explicit --cache label")
    if not 1024 <= args.port <= 65535 or not 15 <= args.seconds <= 1800:
        parser.error("Invalid isolated port or duration (15..1800 seconds)")
    data = fixtures(args.fixtures)
    prime_statuses = Counter()
    if args.prime:
        if args.cache != "warm":
            parser.error("--prime requires --cache warm")
        def prime_one(fixture):
            return [request(args.port, fixture, route, args.client == "modern")[0] for route, _ in ROUTES]
        with concurrent.futures.ThreadPoolExecutor(max_workers=min(8, len(data))) as pool:
            for statuses in pool.map(prime_one, data):
                prime_statuses.update(str(status) for status in statuses)
        if any(not 200 <= int(status) < 300 for status in prime_statuses):
            print(json.dumps({"prime_statuses": dict(prime_statuses)}, sort_keys=True))
            raise SystemExit("Fixture preflight did not return successful responses")
    start = time.monotonic() + 0.25
    with concurrent.futures.ThreadPoolExecutor(max_workers=len(data)) as pool:
        futures = [pool.submit(run_client, args.port, fixture, i, len(data), args.rpm, args.seconds,
                               args.client == "modern", args.burst, start) for i, fixture in enumerate(data)]
        samples = [sample for future in futures for sample in future.result()]
    duration = max(args.seconds, time.monotonic() - start)
    report = summarize(samples, duration)
    report.update({"target_rpm": args.rpm, "duration_seconds": round(duration, 2),
                   "fixture_clients": len(data), "client_simulation": args.client,
                   "operator_cache_label": args.cache, "burst": args.burst, "prime_statuses": dict(prime_statuses),
                   "limitations": ["Read workload only; fixture endpoints may do normal bookkeeping.",
                                   "Client modes simulate headers, not Flutter polling.",
                                   "No account CPU, DB query timings or capacity inferred.",
                                   "Compare identical fixture data, cache state, policy and target RPM."]})
    print(json.dumps(report, indent=2, sort_keys=True))


if __name__ == "__main__":
    main()
