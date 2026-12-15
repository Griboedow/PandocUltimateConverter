#!/usr/bin/env python3
"""Run browser tests while owning the PHP server and preserving its exit status."""

import argparse
import collections
import datetime
import json
import os
from pathlib import Path
import signal
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request


def now():
    return datetime.datetime.now(datetime.timezone.utc).isoformat()


def exit_info(process, stopped_by_runner=False):
    code = process.poll() if process is not None else None
    return {
        "pid": process.pid if process is not None else None,
        "returncode": code,
        "signal": signal.Signals(-code).name if code is not None and code < 0 else None,
        "stopped_by_runner": stopped_by_runner,
    }


def stop(process, first_signal=signal.SIGTERM):
    """Stop the entire child group; let Playwright flush reports on SIGINT first."""
    if process is None:
        return False
    was_running = process.poll() is None
    for sig, timeout in [(first_signal, 10), (signal.SIGKILL, 5)]:
        try:
            os.killpg(process.pid, sig)
        except ProcessLookupError:
            break
        if not was_running:
            break
        try:
            process.wait(timeout=timeout)
            break
        except subprocess.TimeoutExpired:
            continue
    return was_running


def mediawiki_ready(url):
    """A login redirect, installer or error page is not a ready MediaWiki API."""
    try:
        with urllib.request.urlopen(url, timeout=1) as response:
            data = json.load(response)
            return (response.status == 200 and isinstance(data, dict)
                    and isinstance(data.get("query"), dict)
                    and isinstance(data["query"].get("general"), dict))
    except (OSError, ValueError, urllib.error.URLError):
        return False


def verify_php_runtime(url, expected_pid, artifact_dir):
    """Check the HTTP SAPI itself; CLI php -i does not describe php -S OPcache."""
    with urllib.request.urlopen(url, timeout=5) as response:
        data = json.load(response)
    (Path(artifact_dir) / "php-runtime.json").write_text(json.dumps(data, indent=2) + "\n")
    if not isinstance(data, dict) or data.get("sapi") != "cli-server" or data.get("pid") != expected_pid:
        raise ValueError("PHP runtime probe did not identify this cli-server process")
    if data.get("opcache_extension_loaded") is not True or data.get("opcache_enabled") is not True:
        raise ValueError("This CI server requires enabled OPcache with JIT disabled")
    ini = data.get("ini", {})
    if ini.get("opcache.jit") != "disable" or ini.get("opcache.jit_buffer_size") != "0":
        raise ValueError("PHP HTTP runtime did not apply JIT disable/buffer_size=0")
    jit = data.get("jit")
    if not isinstance(jit, dict) or jit.get("on") is not False or jit.get("enabled") is not False:
        raise ValueError("PHP HTTP runtime still reports JIT enabled or on, or has no verifiable status")
    print("PHP HTTP runtime: " + json.dumps(data), flush=True)


def supervise(server_command, client_command, *, server_cwd, client_cwd,
              ready_url, artifact_dir, ready_timeout=30, test_timeout=900, runtime_url=None):
    """Return the test status, or fail explicitly when the server is unavailable."""
    artifact_dir = Path(artifact_dir)
    artifact_dir.mkdir(parents=True, exist_ok=True)
    server_log = artifact_dir / "php-server.log"
    report_path = artifact_dir / "server-lifecycle.json"
    report = {"started_at": now(), "ready": False, "outcome": "setup_error", "exit_code": 1}
    server = client = None
    try:
        with server_log.open("wb") as output:
            server = subprocess.Popen(server_command, cwd=server_cwd, stdout=output,
                                      stderr=subprocess.STDOUT, start_new_session=True)
            report["server_pid"] = server.pid
            print(f"PHP server PID: {server.pid}", flush=True)
            deadline = time.monotonic() + ready_timeout
            while server.poll() is None:
                if mediawiki_ready(ready_url):
                    report["ready"] = True
                    report["ready_at"] = now()
                    break
                if time.monotonic() >= deadline:
                    report.update(outcome="readiness_timeout", exit_code=124)
                    break
                time.sleep(0.1)

            if server.poll() is not None:
                report["outcome"] = "server_exited_before_ready"
            elif report["ready"]:
                if runtime_url:
                    report["outcome"] = "runtime_verification_failed"
                    verify_php_runtime(runtime_url, server.pid, artifact_dir)
                    report["runtime_verified"] = True
                    if server.poll() is not None:
                        report["outcome"] = "server_exited_before_tests"
                        raise ValueError("PHP server exited after its runtime probe")
                print("MediaWiki API ready; starting browser tests", flush=True)
                client = subprocess.Popen(client_command, cwd=client_cwd, start_new_session=True)
                deadline = time.monotonic() + test_timeout
                while True:
                    if server.poll() is not None:
                        report.update(outcome="server_exited_during_tests", exit_code=1)
                        break
                    code = client.poll()
                    if code is not None:
                        report.update(outcome="tests_completed", exit_code=code if code >= 0 else 128 - code)
                        break
                    if time.monotonic() >= deadline:
                        report.update(outcome="test_timeout", exit_code=124)
                        break
                    time.sleep(0.1)
    except (OSError, ValueError) as error:
        report["error"] = str(error)
    except KeyboardInterrupt:
        report.update(outcome="interrupted", exit_code=130)
    finally:
        # Record the observed exit before intentional cleanup can replace it.
        report["server_before_cleanup"] = exit_info(server)
        report["client_before_cleanup"] = exit_info(client)
        if report["outcome"] == "tests_completed" and server.poll() is not None:
            report.update(outcome="server_exited_during_tests", exit_code=1)
        client_stopped = stop(client, signal.SIGINT)
        server_stopped = stop(server)
        report["server"] = exit_info(server, server_stopped)
        report["client"] = exit_info(client, client_stopped)
        report["finished_at"] = now()
        report_path.write_text(json.dumps(report, indent=2) + "\n")
        print(json.dumps(report), flush=True)
        if report["exit_code"] and server_log.exists():
            print("Last PHP server log lines:", file=sys.stderr)
            with server_log.open(errors="replace") as output:
                print("".join(collections.deque(output, maxlen=60)), file=sys.stderr)
    return report["exit_code"]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--server-root", required=True, type=Path)
    parser.add_argument("--base-url", default=os.environ.get("MW_BASE_URL", "http://127.0.0.1:8080"))
    parser.add_argument("--artifacts", required=True, type=Path)
    parser.add_argument("--php", default="php")
    parser.add_argument("--ready-timeout", type=float, default=30)
    parser.add_argument("--test-timeout", type=float, default=900)
    parser.add_argument("command", nargs=argparse.REMAINDER)
    args = parser.parse_args()
    command = args.command[1:] if args.command[:1] == ["--"] else args.command
    if not command:
        parser.error("a browser test command is required after --")
    from urllib.parse import urlsplit
    address = urlsplit(args.base_url)
    if address.scheme != "http" or address.hostname != "127.0.0.1" or not address.port:
        parser.error("--base-url must be http://127.0.0.1:PORT")
    # Treat a CI cancellation like Ctrl-C so both children are reaped and status is saved.
    def interrupt(_signum, _frame):
        raise KeyboardInterrupt
    signal.signal(signal.SIGTERM, interrupt)
    # This disposable endpoint exposes selected runtime settings, never phpinfo/env.
    # Its random name avoids overwriting anything in the MediaWiki checkout.
    with tempfile.NamedTemporaryFile(prefix="puc-ci-runtime-", suffix=".php",
                                     dir=args.server_root, delete=False) as probe:
        probe.write(Path(__file__).with_name("php_runtime.php").read_bytes())
    try:
        return supervise(
            [args.php, "-d", "max_execution_time=0", "-d", "opcache.jit=disable",
             "-d", "opcache.jit_buffer_size=0", "-S", f"127.0.0.1:{address.port}"], command,
            server_cwd=args.server_root, client_cwd=Path.cwd(),
            ready_url=args.base_url.rstrip("/") + "/api.php?action=query&meta=siteinfo&format=json",
            artifact_dir=args.artifacts, ready_timeout=args.ready_timeout, test_timeout=args.test_timeout,
            runtime_url=args.base_url.rstrip("/") + "/" + Path(probe.name).name,
        )
    finally:
        Path(probe.name).unlink(missing_ok=True)


if __name__ == "__main__":
    sys.exit(main())
