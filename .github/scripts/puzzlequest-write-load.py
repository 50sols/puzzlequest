#!/usr/bin/env python3
"""Actual authenticated gameplay writes and concurrent idempotency races; CI only."""
import concurrent.futures
import http.client
import json
import os
import sys
import time
import uuid
from collections import Counter
from pathlib import Path

if (os.environ.get("GITHUB_ACTIONS") != "true" or os.environ.get("APP_ENV") != "testing"
        or os.environ.get("DB_HOST") != "127.0.0.1" or os.environ.get("DB_DATABASE") != "pq_perf_contract"
        or os.environ.get("DB_USERNAME") != "pq_perf_ci" or os.environ.get("DB_URL") != ""
        or os.environ.get("PQ_ISOLATED_FIXTURE_ONLY") != "YES"):
    raise SystemExit("Disposable CI only")
port = int(sys.argv[1])
fixture, output = map(Path, sys.argv[2:])
temp = Path(os.environ["RUNNER_TEMP"]).resolve()
if not 1024 <= port <= 65535 or fixture.parent.resolve() != temp or output.parent.resolve() != temp:
    raise SystemExit("Unsafe fixture or port")
if fixture.name != "pq-load-fixtures.json" or output.name != "pq-write-results.json":
    raise SystemExit("Invalid fixture filenames")
players = json.loads(fixture.read_text())
if len(players) != 20:
    raise SystemExit("Expected twenty isolated accounts")


def key():
    return str(uuid.uuid4())


def call(player, route, body, operation, records):
    conn = http.client.HTTPConnection("127.0.0.1", port, timeout=20)
    started = time.monotonic()
    try:
        conn.request("POST", "/api/v1/" + route,
                     body=json.dumps(body, separators=(",", ":")),
                     headers={"Authorization": "Bearer " + player["token"], "Accept": "application/json",
                              "Content-Type": "application/json", "Idempotency-Key": operation})
        response = conn.getresponse()
        payload = response.read(2 * 1024 * 1024 + 1)
        if len(payload) > 2 * 1024 * 1024:
            raise RuntimeError("Oversized fixture response")
        records.append((response.status, (time.monotonic() - started) * 1000))
        return response.status, json.loads(payload), response.getheader("Idempotency-Replayed")
    finally:
        conn.close()


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def race(player, other):
    records = []
    status, started, _ = call(player, "attempts", {"level_id": player["level"]}, key(), records)
    require(status == 201, f"Attempt creation failed: {status}")
    attempt = started["id"]
    route = f"attempts/{attempt}/events"
    events = [{"event_id": key(), "piece_id": piece["id"], "anchor": piece["anchor"]}
              for piece in player["pieces"]]
    partial = {"events": events[:1]}
    op = key()
    # Two simultaneous identical operations on the same account and attempt.
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        pair = list(pool.map(lambda _: call(player, route, partial, op, records), range(2)))
    require(all(status == 200 and len(body["placed_piece_ids"]) == 1 for status, body, _ in pair),
            "Partial placement race failed")
    require(sum(replay == "true" for _, _, replay in pair) == 1, "Idempotent replay not observed exactly once")
    status, body, _ = call(player, route, partial, key(), records)
    require(status == 200 and len(body["placed_piece_ids"]) == 1, "Event replay duplicated piece")
    status, _, _ = call(player, route, {"events": events[1:2]}, op, records)
    require(status == 409, f"Idempotency key body conflict not rejected: {status}")
    rejected = {"event_id": key(), "piece_id": events[1]["piece_id"], "anchor": events[1]["anchor"]}
    conflict = dict(events[1], event_id=events[0]["event_id"])
    status, _, _ = call(player, route, {"events": [rejected, conflict]}, key(), records)
    require(status == 409, f"Atomic event conflict not rejected: {status}")
    status, _, _ = call(other, route, {"events": events[1:2]}, key(), records)
    require(status == 404, f"Cross-account write not rejected: {status}")
    finish = {"events": events[1:]}
    finish_key = key()
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        pair = list(pool.map(lambda _: call(player, route, finish, finish_key, records), range(2)))
    require(all(status == 200 and body["state"] == "completed" and
                len(body["placed_piece_ids"]) == len(events) for status, body, _ in pair),
            "Concurrent completion failed: " + json.dumps([
                {"status": status, "state": body.get("state"), "error": body.get("error"),
                 "placed_count": len(body.get("placed_piece_ids", [])), "replay": replay}
                for status, body, replay in pair], sort_keys=True))
    require(sum(replay == "true" for _, _, replay in pair) == 1, "Completion replay not observed")
    return {"uid": player["uid"], "attempt": attempt, "level": player["level"],
            "event_ids": [e["event_id"] for e in events], "rejected_event": rejected["event_id"]}, records


started = time.monotonic()
with concurrent.futures.ThreadPoolExecutor(max_workers=20) as pool:
    tasks = [pool.submit(race, p, players[(i + 1) % len(players)]) for i, p in enumerate(players)]
    results = [task.result() for task in tasks]
duration = max(.001, time.monotonic() - started)
rows = [record for _, records in results for record in records]
latencies = sorted(elapsed for _, elapsed in rows)
import math
def percentile(q):
    return round(latencies[max(0, math.ceil(len(latencies) * q) - 1)], 2)
os.umask(0o077)
with output.open("x", encoding="utf-8") as stream:
    json.dump([row for row, _ in results], stream)
print(json.dumps({"scenario": "20 simultaneous authenticated gameplay writers; duplicate event and operation races",
                  "requests": len(rows), "observed_rpm": round(60 * len(rows) / duration, 2),
                  "duration_seconds": round(duration, 3), "statuses": dict(Counter(s for s, _ in rows)),
                  "p50_ms": percentile(.5), "p95_ms": percentile(.95), "p99_ms": percentile(.99),
                  "expected_conflicts_and_forbidden": True,
                  "scope": "Burst of real API writes on disposable MariaDB; not a production capacity measurement."},
                 sort_keys=True), flush=True)
