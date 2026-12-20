import asyncio
import importlib.util
import json
from pathlib import Path
import sys
import tempfile
import unittest

DEV_DIR = Path(__file__).resolve().parents[1]
CHECK = DEV_DIR / "check-mago.py"


def load_check():
    spec = importlib.util.spec_from_file_location("check_mago", CHECK)
    assert spec and spec.loader
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class AnalyzeReportTest(unittest.TestCase):
    def test_a_json_report_line_is_read_as_the_language_servers_zero_based_line(self):
        report = {"issues": [{
            "code": "invalid-return-statement",
            "annotations": [
                {"kind": "Primary", "span": {"file_id": {"name": "src/Broken.php"},
                                             "start": {"offset": 38, "line": 2, "column": 33},
                                             "end": {"offset": 45, "line": 2, "column": 40}}},
                {"kind": "Secondary", "span": {"file_id": {"name": "src/Broken.php"},
                                               "start": {"offset": 25, "line": 2, "column": 20},
                                               "end": {"offset": 28, "line": 2, "column": 23}}},
            ],
        }]}
        with tempfile.TemporaryDirectory() as directory:
            launcher = Path(directory) / "symple-mago"
            launcher.write_text("#!/bin/sh\ncat <<'JSON'\n" + json.dumps(report) + "\nJSON\nexit 1\n")
            launcher.chmod(0o755)
            status, diagnostics = load_check().analyze(launcher, Path(directory), "src/Broken.php")
        self.assertEqual(1, status)
        self.assertEqual({"src/Broken.php": {("invalid-return-statement", 1)}}, diagnostics)

    def test_stale_refusal_check_rejects_stale_success_and_unrelated_errors(self):
        mod = load_check()
        # Accepted: raised with staleness/prepare diagnostic.
        mod.assert_stale_refusal({"raised": True, "error": "Prepared reference is stale; run symple prepare."})
        mod.assert_stale_refusal({"raised": True, "error": "Preparation expired: run symple prepare first."})
        # Rejected: silent stale success or unrelated exception.
        for bad in (
            {"raised": False, "error": None, "value": {"resolved_class": "App\\OldGateway"}},
            {"raised": True, "error": "SyntaxError: unexpected EOF"},
            "not-a-dict",
        ):
            with self.subTest(bad=bad), self.assertRaises(AssertionError):
                mod.assert_stale_refusal(bad)

    def test_extract_repl_session_parses_without_regex(self):
        mod = load_check()
        self.assertEqual("sess_42-ok", mod._extract_repl_session("Use session id `sess_42-ok` to run Python."))
        self.assertEqual("abc123", mod._extract_repl_session('Start REPL with session "abc123".'))
        self.assertIsNone(mod._extract_repl_session("No session identifier present."))

    def test_stdlib_stdio_mcp_client_speaks_jsonrpc_handshake_and_tool_call(self):
        mod = load_check()
        fake_server = (
            "import json, sys\n"
            "for line in sys.stdin:\n"
            "    msg = json.loads(line)\n"
            "    if msg.get('method') == 'initialize':\n"
            "        print(json.dumps({'jsonrpc': '2.0', 'id': msg['id'], 'result': {'protocolVersion': '2024-11-05'}}), flush=True)\n"
            "    elif msg.get('method') == 'tools/call':\n"
            "        name = msg['params']['name']\n"
            "        text = 'Use session `sess_test`.' if name == 'initial_instructions' else '{\"ok\": true}'\n"
            "        print(json.dumps({'jsonrpc': '2.0', 'id': msg['id'], 'result': {'content': [{'type': 'text', 'text': text}], 'isError': False}}), flush=True)\n"
        )
        with tempfile.TemporaryDirectory() as directory:
            server = Path(directory) / "server.py"
            server.write_text(fake_server, encoding="utf-8")
            launcher = Path(directory) / "fake-launcher"
            launcher.write_text(f"#!/bin/sh\nexec {sys.executable} {server}\n", encoding="utf-8")
            launcher.chmod(0o755)

            async def _run():
                async with mod.provider_session(launcher, Path(directory)) as repl:
                    return json.loads(await repl("1+1"))

            self.assertEqual({"ok": True}, asyncio.run(_run()))


if __name__ == "__main__":
    unittest.main()
