"""Exercise failures that previously produced an unexplained green rerun."""

import contextlib
import importlib.util
import io
import json
import os
from pathlib import Path
import shlex
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import unittest


spec = importlib.util.spec_from_file_location("browser_runner", Path(__file__).with_name("browser_runner.py"))
runner = importlib.util.module_from_spec(spec)
spec.loader.exec_module(runner)

SERVER = r'''
from http.server import BaseHTTPRequestHandler, HTTPServer
import json, os, signal, sys
mode, port = sys.argv[1:]
if mode == "exit":
    sys.exit(42)
class Handler(BaseHTTPRequestHandler):
    def log_message(self, *_): pass
    def do_GET(self):
        if self.path == "/die" or (self.path == "/runtime" and mode == "die-probe"):
            os.kill(os.getpid(), signal.SIGTERM)
        self.send_response(503 if mode == "unready" else 200)
        self.end_headers()
        if self.path == "/runtime":
            self.wfile.write(json.dumps({
                "pid": os.getpid(), "sapi": "cli-server", "opcache_extension_loaded": True,
                "opcache_enabled": mode != "opcache-off",
                "ini": {"opcache.jit": "disable", "opcache.jit_buffer_size": "0"},
                "jit": {"on": True, "enabled": True},
            }).encode())
            return
        self.wfile.write(b"installer" if mode == "html" else b'{"query":{"general":{"sitename":"Fixture"}}}')
HTTPServer(("127.0.0.1", int(port)), Handler).serve_forever()
'''


class BrowserRunnerTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            self.port = sock.getsockname()[1]
        self.url = f"http://127.0.0.1:{self.port}"

    def tearDown(self):
        self.temp.cleanup()

    def run_case(self, mode="ready", client="pass", ready_timeout=3, test_timeout=5, runtime_url=None):
        with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
            code = runner.supervise(
                [sys.executable, "-u", "-c", SERVER, mode, str(self.port)],
                [sys.executable, "-c", client],
                server_cwd=self.root, client_cwd=self.root, ready_url=self.url,
                artifact_dir=self.root, ready_timeout=ready_timeout, test_timeout=test_timeout,
                runtime_url=runtime_url,
            )
        return code, json.loads((self.root / "server-lifecycle.json").read_text())

    def assert_reaped(self, pid):
        with self.assertRaises(ProcessLookupError):
            import os
            os.kill(pid, 0)

    def test_success_stops_the_server_after_client_finishes(self):
        code, report = self.run_case(client="from pathlib import Path; Path('ran').touch()")
        self.assertEqual(0, code)
        self.assertTrue((self.root / "ran").exists())
        self.assertEqual("tests_completed", report["outcome"])
        self.assertTrue(report["server"]["stopped_by_runner"])
        self.assert_reaped(report["server"]["pid"])

    def test_client_failure_code_is_preserved(self):
        code, report = self.run_case(client="import sys; sys.exit(7)")
        self.assertEqual(7, code)
        self.assertEqual(7, report["client"]["returncode"])
        self.assertTrue(report["server"]["stopped_by_runner"])
        self.assert_reaped(report["server"]["pid"])

    def test_client_signal_is_preserved(self):
        code, report = self.run_case(client="import os, signal; os.kill(os.getpid(), signal.SIGTERM)")
        self.assertEqual(128 + signal.SIGTERM, code)
        self.assertEqual("SIGTERM", report["client"]["signal"])
        self.assertFalse(report["client"]["stopped_by_runner"])
        self.assert_reaped(report["server"]["pid"])

    def test_test_deadline_stops_both_children(self):
        client = "import signal, sys, time; signal.signal(signal.SIGINT, lambda *_: sys.exit(130)); time.sleep(30)"
        code, report = self.run_case(client=client, test_timeout=0.2)
        self.assertEqual(124, code)
        self.assertEqual("test_timeout", report["outcome"])
        self.assertTrue(report["client"]["stopped_by_runner"])
        self.assertTrue(report["server"]["stopped_by_runner"])
        self.assert_reaped(report["client"]["pid"])
        self.assert_reaped(report["server"]["pid"])

    def test_server_exit_before_readiness_never_starts_client(self):
        code, report = self.run_case(mode="exit", client="from pathlib import Path; Path('ran').touch()")
        self.assertNotEqual(0, code)
        self.assertEqual("server_exited_before_ready", report["outcome"])
        self.assertEqual(42, report["server"]["returncode"])
        self.assertFalse(report["server"]["stopped_by_runner"])
        self.assertIsNone(report["client"]["pid"])
        self.assertFalse((self.root / "ran").exists())

    def test_http_failure_or_installer_cannot_pass_readiness(self):
        for mode in ["unready", "html"]:
            with self.subTest(mode=mode):
                code, report = self.run_case(mode=mode, ready_timeout=0.3,
                                             client="from pathlib import Path; Path('ran').touch()")
                self.assertEqual(124, code)
                self.assertEqual("readiness_timeout", report["outcome"])
                self.assertIsNone(report["client"]["pid"])
                self.assertFalse((self.root / "ran").exists())
                self.assert_reaped(report["server"]["pid"])

    def test_server_death_records_signal_and_stops_client(self):
        client = f'''
import signal, sys, time, urllib.request
signal.signal(signal.SIGINT, lambda *_: sys.exit(130))
try:
    urllib.request.urlopen({(self.url + '/die')!r}, timeout=2).read()
except Exception:
    pass
time.sleep(30)
'''
        code, report = self.run_case(client=client)
        self.assertNotEqual(0, code)
        self.assertEqual("server_exited_during_tests", report["outcome"])
        self.assertEqual(-signal.SIGTERM, report["server"]["returncode"])
        self.assertEqual("SIGTERM", report["server"]["signal"])
        self.assertFalse(report["server"]["stopped_by_runner"])
        self.assertTrue(report["client"]["stopped_by_runner"])
        self.assert_reaped(report["client"]["pid"])

    def test_jit_on_rejects_runtime_even_when_ini_claims_it_is_disabled(self):
        code, report = self.run_case(runtime_url=self.url + "/runtime",
                                     client="from pathlib import Path; Path('ran').touch()")
        self.assertEqual(1, code)
        self.assertEqual("runtime_verification_failed", report["outcome"])
        self.assertIn("still reports JIT", report["error"])
        self.assertFalse((self.root / "ran").exists())
        self.assertIsNone(report["client"]["pid"])
        self.assertTrue(json.loads((self.root / "php-runtime.json").read_text())["jit"]["on"])
        self.assert_reaped(report["server"]["pid"])

    def test_disabled_opcache_and_probe_death_never_start_client(self):
        for mode in ["opcache-off", "die-probe"]:
            with self.subTest(mode=mode):
                code, report = self.run_case(mode=mode, runtime_url=self.url + "/runtime",
                                             client="from pathlib import Path; Path('ran').touch()")
                self.assertEqual(1, code)
                self.assertEqual("runtime_verification_failed", report["outcome"])
                self.assertIsNone(report["client"]["pid"])
                self.assertFalse((self.root / "ran").exists())
                if mode == "die-probe":
                    self.assertEqual("SIGTERM", report["server"]["signal"])
                    self.assertFalse(report["server"]["stopped_by_runner"])
                else:
                    self.assertIn("requires enabled OPcache", report["error"])
                self.assert_reaped(report["server"]["pid"])


class PHPHTTPRuntimeTest(unittest.TestCase):
    """Use a real PHP HTTP SAPI to verify -d flags, not a command-line mock."""

    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            self.port = sock.getsockname()[1]
        self.url = f"http://127.0.0.1:{self.port}"
        php = shutil.which(os.environ.get("PUC_TEST_PHP", "php"))
        self.assertIsNotNone(php, "These HTTP tests require PHP with OPcache; set PUC_TEST_PHP if needed")
        check = subprocess.run([php, "-r", "exit(extension_loaded('Zend OPcache') ? 0 : 1);"],
                               capture_output=True, text=True, timeout=5)
        self.assertEqual(0, check.returncode, "The selected PHP has no OPcache: " + check.stderr)
        self.php = self.root / "php-with-jit"
        self.php.write_text("#!/bin/sh\nexec " + shlex.quote(php) +
                            ' -d opcache.enable=1 -d opcache.enable_cli=0'
                            ' -d opcache.jit=1235 -d opcache.jit_buffer_size=16M "$@"\n')
        self.php.chmod(0o700)
        (self.root / "api.php").write_text('<?php echo \'{"query":{"general":{"sitename":"Fixture"}}}\';')

    def test_cli_disables_http_jit_and_preserves_enabled_opcache(self):
        artifacts = self.root / "artifacts"
        process = subprocess.run([
            sys.executable, str(Path(runner.__file__)), "--server-root", str(self.root),
            "--base-url", self.url, "--artifacts", str(artifacts), "--php", str(self.php),
            "--ready-timeout", "3", "--test-timeout", "5", "--", sys.executable, "-c",
            f"from pathlib import Path; Path({str(self.root / 'ran')!r}).touch()",
        ], capture_output=True, text=True, timeout=15)
        self.assertEqual(0, process.returncode, process.stdout + process.stderr)
        runtime = json.loads((artifacts / "php-runtime.json").read_text())
        lifecycle = json.loads((artifacts / "server-lifecycle.json").read_text())
        self.assertTrue((self.root / "ran").exists())
        self.assertTrue(lifecycle["runtime_verified"])
        self.assertEqual("cli-server", runtime["sapi"])
        self.assertEqual(lifecycle["server_pid"], runtime["pid"])
        self.assertEqual("disable", runtime["ini"]["opcache.jit"])
        self.assertEqual("0", runtime["ini"]["opcache.jit_buffer_size"])
        self.assertEqual("0", runtime["ini"]["opcache.enable_cli"])
        self.assertTrue(runtime["opcache_enabled"])
        self.assertFalse(runtime["jit"]["on"])
        self.assertFalse(runtime["jit"]["enabled"])
        self.assertEqual([], list(self.root.glob("puc-ci-runtime-*.php")))

    def test_actual_http_jit_defaults_are_rejected_before_client_starts(self):
        shutil.copyfile(Path(runner.__file__).with_name("php_runtime.php"), self.root / "runtime.php")
        with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
            code = runner.supervise(
                [str(self.php), "-S", f"127.0.0.1:{self.port}"],
                [sys.executable, "-c", "from pathlib import Path; Path('ran').touch()"],
                server_cwd=self.root, client_cwd=self.root, ready_url=self.url + "/api.php",
                artifact_dir=self.root, ready_timeout=3, test_timeout=5,
                runtime_url=self.url + "/runtime.php",
            )
        report = json.loads((self.root / "server-lifecycle.json").read_text())
        runtime = json.loads((self.root / "php-runtime.json").read_text())
        self.assertEqual(1, code)
        self.assertEqual("runtime_verification_failed", report["outcome"])
        self.assertFalse((self.root / "ran").exists())
        self.assertIsNone(report["client"]["pid"])
        self.assertEqual("1235", runtime["ini"]["opcache.jit"])
        self.assertTrue(runtime["opcache_enabled"])
        self.assertTrue(runtime["jit"]["enabled"])
        self.assertTrue(runtime["jit"]["on"])


if __name__ == "__main__":
    unittest.main()
