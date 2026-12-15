#!/usr/bin/env python3
"""Bounded comparison of normal MediaWiki login requests under a GDB parent."""

import argparse
import json
import os
from pathlib import Path
import resource
import shutil
import signal
import subprocess
import tempfile
import time
import urllib.request

from browser_runner import now, stop


def save(path, data):
    Path(path).write_text(json.dumps(data, indent=2) + "\n")


def debugger_script(state_path):
    # Frame arguments and locals can contain request data; deliberately omit them.
    return """set pagination off
set confirm off
set auto-load off
set debuginfod enabled off
set disable-randomization off
set startup-with-shell off
set print frame-arguments none
set print entry-values no
handle SIGPIPE nostop noprint pass
handle SIGTERM nostop noprint pass
handle SIGINT nostop noprint pass
handle SIGSEGV stop print pass
handle SIGBUS stop print pass
handle SIGILL stop print pass
handle SIGABRT stop print pass
python
import gdb, json, os
state_path = """ + repr(str(state_path)) + """
state = {"inferior_pid": None, "signals": [], "exit_code": None, "finished": False}
last_signal = None
def persist():
    with open(state_path + ".tmp", "w") as stream:
        json.dump(state, stream, indent=2)
    os.replace(state_path + ".tmp", state_path)
def continued(event):
    global last_signal
    last_signal = None
    state["inferior_pid"] = gdb.selected_inferior().pid
    persist()
def stopped(event):
    global last_signal
    last_signal = event.stop_signal if isinstance(event, gdb.SignalEvent) else None
def exited(event):
    state["exit_code"] = getattr(event, "exit_code", None)
    persist()
gdb.events.cont.connect(continued)
gdb.events.stop.connect(stopped)
gdb.events.exited.connect(exited)
try:
    gdb.execute("run")
    # A PHP signal handler might consume a signal. Record the stop and pass the
    # original signal on; do not label it a fatal exit without observing the exit.
    for stop_index in range(3):
        if not gdb.selected_inferior().pid:
            break
        observed = last_signal
        if observed not in ("SIGSEGV", "SIGBUS", "SIGILL", "SIGABRT"):
            state["unexpected_stop"] = observed
            persist()
            break
        state["signals"].append(observed)
        persist()
        gdb.write("PUC_NATIVE_STOP " + observed + "\\n")
        gdb.execute("thread apply all bt 40")
        gdb.execute("signal " + observed)
    if gdb.selected_inferior().pid:
        state["diagnostic_stop_limit"] = True
        gdb.execute("kill")
except gdb.error as error:
    state["gdb_error"] = str(error)
finally:
    state["finished"] = True
    persist()
end
"""


def read_runtime(url, debugger, deadline):
    while time.monotonic() < deadline:
        if debugger.poll() is not None:
            raise RuntimeError("Debugger/PHP exited before the HTTP runtime probe")
        try:
            with urllib.request.urlopen(url, timeout=1) as response:
                data = json.load(response)
                if response.status != 200 or not isinstance(data, dict):
                    raise ValueError("Invalid runtime response")
                return data
        except (OSError, ValueError):
            time.sleep(0.1)
    raise TimeoutError("PHP runtime probe did not become ready within 30 seconds")


def verify_runtime(data, native, mode):
    if data.get("sapi") != "cli-server" or data.get("pid") != native.get("inferior_pid"):
        raise ValueError("HTTP response did not come from the GDB inferior")
    if data.get("opcache_enabled") is not True:
        raise ValueError("OPcache must be enabled in both configurations")
    expected_jit, expected_buffer = ("1235", "256M") if mode == "function-jit" else ("disable", "0")
    if data.get("ini", {}).get("opcache.jit") != expected_jit:
        raise ValueError("Unexpected effective JIT configuration")
    if data.get("ini", {}).get("opcache.jit_buffer_size") != expected_buffer:
        raise ValueError("Unexpected effective JIT buffer configuration")
    jit = data.get("jit", {})
    expected_on = mode == "function-jit"
    if jit.get("on") is not expected_on or jit.get("enabled") is not expected_on:
        raise ValueError("Actual JIT status does not match the requested configuration")


def run_case(args, mode, directory, probe):
    directory.mkdir()
    state_path = directory / "native-process.json"
    script_path = directory / "capture.gdb"
    script_path.write_text(debugger_script(state_path))
    jit = ["-d", "opcache.jit=1235", "-d", "opcache.jit_buffer_size=256M"] if mode == "function-jit" else [
        "-d", "opcache.jit=disable", "-d", "opcache.jit_buffer_size=0"]
    command = ["gdb", "--batch", "--quiet", "--nx", "--return-child-result", "-x", str(script_path),
               "--args", args.php, "-d", "max_execution_time=0", *jit, "-S", "127.0.0.1:8080"]
    result = {"mode": mode, "started_at": now(), "outcome": "setup_error", "exit_code": 1}
    debugger = browser = None
    try:
        with (directory / "php-and-gdb.log").open("wb") as server_log, \
                (directory / "browser.log").open("wb") as browser_log:
            debugger = subprocess.Popen(command, cwd=args.server_root, stdout=server_log,
                                        stderr=subprocess.STDOUT, start_new_session=True)
            data = read_runtime("http://127.0.0.1:8080/" + probe.name, debugger, time.monotonic() + 30)
            save(directory / "php-runtime.json", data)
            native = json.loads(state_path.read_text())
            verify_runtime(data, native, mode)
            result["runtime_verified"] = True
            result["php_pid"] = data["pid"]
            environment = dict(os.environ, PUC_DIAGNOSTIC_ARTIFACTS=str(directory))
            browser = subprocess.Popen(
                ["npx", "playwright", "test", "--config", "diagnostic.config.js"],
                cwd=args.playwright_dir, stdout=browser_log, stderr=subprocess.STDOUT,
                env=environment, start_new_session=True)
            deadline = time.monotonic() + 90
            while True:
                if debugger.poll() is not None:
                    result["outcome"] = "php_or_debugger_exited_during_browser"
                    break
                code = browser.poll()
                if code is not None:
                    result.update(outcome="browser_completed", exit_code=code if code >= 0 else 128 - code)
                    break
                if time.monotonic() >= deadline:
                    result.update(outcome="browser_timeout", exit_code=124)
                    break
                time.sleep(0.1)
    except (OSError, ValueError, RuntimeError) as error:
        result["error"] = str(error)
    finally:
        result["debugger_before_cleanup"] = debugger.poll() if debugger else None
        result["browser_before_cleanup"] = browser.poll() if browser else None
        result["browser_stopped_by_driver"] = stop(browser, signal.SIGINT)
        # PHP is GDB's child here. Keep this isolated from the normal supervisor.
        native = json.loads(state_path.read_text()) if state_path.exists() else {}
        result["php_stopped_by_driver"] = False
        if debugger and debugger.poll() is None and native.get("inferior_pid"):
            try:
                os.kill(native["inferior_pid"], signal.SIGTERM)
                result["php_stopped_by_driver"] = True
            except ProcessLookupError:
                pass
            try:
                debugger.wait(timeout=5)
            except subprocess.TimeoutExpired:
                pass
        stop(debugger)
        result["debugger_exit_code"] = debugger.poll() if debugger else None
        native = json.loads(state_path.read_text()) if state_path.exists() else {}
        result["native"] = native
        if native.get("signals") or native.get("gdb_error") or native.get("diagnostic_stop_limit"):
            result["exit_code"] = 1
        if result["debugger_before_cleanup"] is not None:
            result["exit_code"] = 1
        report_path = directory / "playwright-results.json"
        if report_path.exists():
            result["browser_stats"] = json.loads(report_path.read_text()).get("stats")
        result["finished_at"] = now()
        save(directory / "case-summary.json", result)
        print(json.dumps(result), flush=True)
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--server-root", type=Path, required=True)
    parser.add_argument("--database-root", type=Path, required=True)
    parser.add_argument("--playwright-dir", type=Path, required=True)
    parser.add_argument("--artifacts", type=Path, required=True)
    parser.add_argument("--rounds", type=int, default=3, choices=range(1, 6))
    parser.add_argument("--php", default=shutil.which("php"))
    args = parser.parse_args()
    if not args.php or not shutil.which("gdb"):
        parser.error("PHP and GDB are required")
    args.php = str(Path(args.php).resolve())
    for key in ["server_root", "database_root", "playwright_dir", "artifacts"]:
        setattr(args, key, getattr(args, key).resolve())
    if args.database_root.parent != Path("/tmp") or not args.database_root.name.startswith("mwdb-"):
        parser.error("Only a disposable /tmp/mwdb-* database directory is supported")
    if not args.database_root.is_dir():
        parser.error("Install the disposable SQLite wiki before running diagnostics")
    # GDB can produce useful backtraces without creating or publishing a core file.
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
    args.artifacts.mkdir(parents=True, exist_ok=True)
    results = []
    with tempfile.TemporaryDirectory(prefix="puc-runtime-seed-") as seed:
        backup = Path(seed) / "database"
        shutil.copytree(args.database_root, backup)
        with tempfile.NamedTemporaryFile(prefix="puc-ci-runtime-", suffix=".php",
                                         dir=args.server_root, delete=False) as handle:
            handle.write(Path(__file__).with_name("php_runtime.php").read_bytes())
        probe = Path(handle.name)
        try:
            for round_number in range(1, args.rounds + 1):
                for mode in ["function-jit", "jit-disabled"]:
                    # Reset database/session/ResourceLoader caches, not just PHP.
                    shutil.rmtree(args.database_root)
                    shutil.copytree(backup, args.database_root)
                    shutil.rmtree("/tmp/puc-runtime-cache", ignore_errors=True)
                    Path("/tmp/puc-runtime-cache").mkdir()
                    case = args.artifacts / (str(round_number) + "-" + mode)
                    result = run_case(args, mode, case, probe)
                    results.append(result)
                    save(args.artifacts / "summary.json", {"rounds": args.rounds, "cases": results})
        finally:
            probe.unlink(missing_ok=True)
            shutil.rmtree(args.database_root)
            shutil.copytree(backup, args.database_root)
    # Each failure remains a failure, even if a later experimental case passes.
    return 1 if any(result["exit_code"] for result in results) else 0


if __name__ == "__main__":
    raise SystemExit(main())
