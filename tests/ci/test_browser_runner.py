"""Exercise failures that previously produced an unexplained green rerun."""

import contextlib
import importlib.util
import io
import json
from pathlib import Path
import signal
import socket
import sys
import tempfile
import unittest


spec = importlib.util.spec_from_file_location("browser_runner", Path(__file__).with_name("browser_runner.py"))
runner = importlib.util.module_from_spec(spec)
spec.loader.exec_module(runner)

SERVER = r'''
from http.server import BaseHTTPRequestHandler, HTTPServer
import os, signal, sys
mode, port = sys.argv[1:]
if mode == "exit":
    sys.exit(42)
class Handler(BaseHTTPRequestHandler):
    def log_message(self, *_): pass
    def do_GET(self):
        if self.path == "/die":
            os.kill(os.getpid(), signal.SIGTERM)
        self.send_response(503 if mode == "unready" else 200)
        self.end_headers()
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

    def run_case(self, mode="ready", client="pass", ready_timeout=3, test_timeout=5):
        with contextlib.redirect_stdout(io.StringIO()), contextlib.redirect_stderr(io.StringIO()):
            code = runner.supervise(
                [sys.executable, "-u", "-c", SERVER, mode, str(self.port)],
                [sys.executable, "-c", client],
                server_cwd=self.root, client_cwd=self.root, ready_url=self.url,
                artifact_dir=self.root, ready_timeout=ready_timeout, test_timeout=test_timeout,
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


if __name__ == "__main__":
    unittest.main()
