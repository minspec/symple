import importlib.util
import json
from pathlib import Path
import sys
import tempfile
import types
import unittest
from unittest.mock import patch

CHECK = Path(__file__).resolve().parents[1] / "check-mago.py"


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
        # 1. Genuine stale-preparation refusal -> accepted.
        mod.assert_stale_refusal({
            "raised": True,
            "error": "IncompleteAnalysisError: Symfony preparation is stale; run symple prepare.",
            "text": "IncompleteAnalysisError: Symfony preparation is stale; run symple prepare.",
        })

        # 2. Buggy stale SUCCESS containing 'preparation_generation' -> MUST FAIL (never escape!).
        stale_success_payload = json.dumps({
            "found": True,
            "complete": True,
            "preparation_generation": "a" * 64,
            "resolved_class": "App\\SympleProviderAcceptance\\LocalGateway",
        })
        with self.assertRaises(AssertionError):
            mod.assert_stale_refusal({
                "raised": False,
                "error": None,
                "text": stale_success_payload,
            })

        # 3. Same stale success with preparation_generation stripped -> MUST FAIL.
        no_gen_payload = json.dumps({
            "found": True,
            "complete": True,
            "resolved_class": "App\\SympleProviderAcceptance\\LocalGateway",
        })
        with self.assertRaises(AssertionError):
            mod.assert_stale_refusal({
                "raised": False,
                "error": None,
                "text": no_gen_payload,
            })

        # 4. Unrelated transport/service error -> MUST FAIL (stale refusal not proved).
        with self.assertRaises(AssertionError):
            mod.assert_stale_refusal({
                "raised": True,
                "error": "RuntimeError: connection reset by peer",
                "text": "RuntimeError: connection reset by peer",
            })


if __name__ == "__main__":
    unittest.main()
