#!/usr/bin/env python3
"""Run short controlled HTTP workload scenarios on the isolated CI MariaDB schema."""
import http.client
import json
import os
import signal
import socket
import subprocess
import sys
import time
from pathlib import Path

if (os.environ.get("GITHUB_ACTIONS") != "true" or os.environ.get("APP_ENV") != "testing"
        or os.environ.get("DB_HOST") != "127.0.0.1" or os.environ.get("DB_DATABASE") != "pq_perf_contract"
        or os.environ.get("DB_USERNAME") != "pq_perf_ci" or os.environ.get("DB_URL") != ""):
    raise SystemExit("Isolated CI only")

root = Path(__file__).resolve().parents[2]
script = root / ".github/scripts/puzzlequest-load-fixture.php"
harness = root / ".github/scripts/puzzlequest-load.py"
fixture = Path(os.environ["RUNNER_TEMP"]) / "pq-load-fixtures.json"
log = fixture.with_suffix(".log")
env = dict(os.environ, PQ_ISOLATED_FIXTURE_ONLY="YES", PHP_CLI_SERVER_WORKERS="4",
           CACHE_STORE="file", APP_DEBUG="false", ENFORCE_HTTPS="false", BCRYPT_ROUNDS="4")

with socket.socket() as sock:
    sock.bind(("127.0.0.1", 0))
    port = sock.getsockname()[1]
env["APP_URL"] = f"http://127.0.0.1:{port}"
server = None
try:
    subprocess.run(["php", str(script), str(fixture)], env=env, check=True)
    with log.open("x") as output:
        server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t",
                                   str(root / "PuzzleQuest_Code/backend/public"), str(script)],
                                  env=env, stdout=output, stderr=output, start_new_session=True)
        for _ in range(100):
            if server.poll() is not None:
                raise RuntimeError("Isolated server exited")
            conn = http.client.HTTPConnection("127.0.0.1", port, timeout=2)
            try:
                conn.request("GET", "/api/v1/status")
                response = conn.getresponse()
                data = json.loads(response.read())
                if response.status == 200 and data.get("service") == "PuzzleQuest":
                    break
            except (OSError, ValueError, http.client.HTTPException):
                pass
            finally:
                conn.close()
            time.sleep(.2)
        else:
            raise RuntimeError("Isolated application health check failed")
        for rpm, client, cache, flags in [
            (300, "legacy", "cold", []),
            (600, "modern", "warm", ["--prime"]),
            (1500, "modern", "warm", ["--burst"]),
        ]:
            result = subprocess.run([sys.executable, str(harness), "--port", str(port),
                                     "--fixtures", str(fixture), "--rpm", str(rpm),
                                     "--seconds", "15", "--client", client, "--cache", cache, *flags],
                                    env=env, check=True, text=True, stdout=subprocess.PIPE)
            report = json.loads(result.stdout)
            print(json.dumps(report, sort_keys=True), flush=True)
            statuses = report["total"]["statuses"]
            if not report["total"]["requests"] or any(
                    not (200 <= int(status) < 300 or int(status) == 429) for status in statuses):
                raise RuntimeError("Unexpected isolated workload HTTP outcome")
        writes = fixture.with_name("pq-write-results.json")
        try:
            subprocess.run([sys.executable, str(root / ".github/scripts/puzzlequest-write-load.py"),
                            str(port), str(fixture), str(writes)], env=env, check=True)
            verified = subprocess.run(["php", str(script), "verify-writes", str(writes)], env=env,
                                      check=True, text=True, stdout=subprocess.PIPE)
            result = json.loads(verified.stdout)
            if (result.get("verified_players") != 20 or not result.get("first_rewards_exactly_once")
                    or not result.get("rejected_events_absent") or not result.get("progress_unique")):
                raise RuntimeError("Authoritative write verification did not complete")
            print(json.dumps(result, sort_keys=True), flush=True)
        finally:
            writes.unlink(missing_ok=True)
        print("Short CI read/write workload matrix completed. Not a cPanel capacity certification.")
finally:
    if server is not None:
        try:
            os.killpg(server.pid, signal.SIGTERM)
            server.wait(timeout=5)
        except (ProcessLookupError, subprocess.TimeoutExpired):
            try:
                os.killpg(server.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            server.wait()
    fixture.unlink(missing_ok=True)
    log.unlink(missing_ok=True)
