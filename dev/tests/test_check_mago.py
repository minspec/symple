import importlib.util
import json
from pathlib import Path
import sys
import tempfile
import types
import unittest
from unittest.mock import patch

DEV_DIR = Path(__file__).resolve().parents[1]
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))

from conf_graph import load_config_graph  # noqa: E402

CHECK = DEV_DIR / "check-mago.py"


def load_check():
    """Load check-mago.py without its MCP client, which only the language-server checks use."""
    mcp = types.ModuleType("mcp")
    mcp.ClientSession = mcp.StdioServerParameters = object
    client = types.ModuleType("mcp.client")
    stdio = types.ModuleType("mcp.client.stdio")
    stdio.stdio_client = None
    with patch.dict(sys.modules, {"mcp": mcp, "mcp.client": client, "mcp.client.stdio": stdio}):
        spec = importlib.util.spec_from_file_location("check_mago", CHECK)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
    return module


class AnalyzeReportTest(unittest.TestCase):
    def test_a_json_report_line_is_read_as_the_language_servers_zero_based_line(self):
        # Mago's JSON report numbers lines from 1 and gives a column; the language server's diagnostics count from 0.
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
        replay_cases = load_config_graph().ref("conf.contracts.stale_binding#replay_cases")
        self.assertGreaterEqual(len(replay_cases), 4)

        for case in replay_cases:
            with self.subTest(case=case["id"]):
                outcome = dict(case["outcome"])
                if case["expected_accepted"]:
                    mod.assert_stale_refusal(outcome)
                else:
                    with self.assertRaises(AssertionError) as ctx:
                        mod.assert_stale_refusal(outcome)
                    self.assertIn(case["expected_violation"], str(ctx.exception))

    def test_extract_repl_session_parses_without_regex(self):
        mod = load_check()
        self.assertEqual("sess_42-ok", mod._extract_repl_session("Use session id `sess_42-ok` to run Python."))
        self.assertEqual("abc123", mod._extract_repl_session('Start REPL with session "abc123".'))
        self.assertIsNone(mod._extract_repl_session("No session identifier present."))


if __name__ == "__main__":
    unittest.main()
