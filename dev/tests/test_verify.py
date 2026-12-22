"""Provider verification without a live Docker daemon or a host MCP installation."""
from contextlib import redirect_stdout
import importlib.util
import io
import json
from pathlib import Path
import subprocess
import sys
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import AsyncMock, patch


SCRIPT = Path(__file__).resolve().parents[2] / "resources/mago/serena/verify.py"
DOMAIN_SRC = SCRIPT.parent / "domain/src"
if str(DOMAIN_SRC) not in sys.path:
    sys.path.insert(0, str(DOMAIN_SRC))

from symple_php_domain import freshness  # noqa: E402

spec = importlib.util.spec_from_file_location("symple_verify", SCRIPT)
verify = importlib.util.module_from_spec(spec)
spec.loader.exec_module(verify)


def response(text, *, error=False):
    return SimpleNamespace(is_error=error, content=[SimpleNamespace(type="text", text=text)])


class VerificationTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name).resolve()
        (self.root / "composer.json").write_text(json.dumps({
            "config": {"bin-dir": "./tools"}, "extra": {"symple": {"state-dir": "state"}},
        }))
        (self.root / "tools").mkdir()
        (self.root / "tools/symple-mago").touch()
        (self.root / "Example.php").touch()
        (self.root / "mago.toml").touch()
        (self.root / "state").mkdir()
        (self.root / "state/setup-ownership.json").write_text(json.dumps({"meta": {"state/mcp.json": {"server_name": "local"}}}))
        self.binding("/host")
        self.enterContext(patch.object(freshness, "PROJECT", self.root))
        self.generation = self.enterContext(patch.object(freshness, "preparation_generation", return_value="generation"))
        self.client = AsyncMock()
        self.client.__aenter__.return_value = self.client
        self.streams = AsyncMock()
        self.streams.__aenter__.return_value = ()
        self.modules = {
            "mcp": SimpleNamespace(ClientSession=lambda: self.client, StdioServerParameters=SimpleNamespace),
            "mcp.client.stdio": SimpleNamespace(stdio_client=lambda *args, **kwargs: self.streams),
        }
        self.active = response("Active language servers: symple-php.\nSession ID is 'test'.")
        self.overview = response('{"Class": ["Example"]}')
        self.worker = {"symple-wiring": {"enabled": True, "command": ["php", "state/mago/worker.php"]}}

    def binding(self, host):
        entry = {"command": host + "/tools/symple-mago", "args": ["--project-root", host, "serena"]}
        (self.root / "state/mcp.json").write_text(json.dumps({"mcpServers": {"local": entry}}))

    def report(self, *responses, worker_result=None):
        output = io.StringIO()
        self.client.call_tool = AsyncMock(side_effect=responses)
        config = SimpleNamespace(stdout=json.dumps(self.worker))
        with patch.dict(sys.modules, self.modules), \
                patch.object(subprocess, "run", side_effect=[config, worker_result]), redirect_stdout(output):
            status = verify.main(["--trust-project-code", "/host", "mago.toml", "Example.php", "Example/run"])
        self.assertEqual(2, status)
        self.assertNotIn("internal details", output.getvalue())
        report = json.loads(output.getvalue())
        self.assertEqual("incomplete", report["status"])
        return report["checks"]

    def test_stale_binding_stops_before_project_execution(self):
        self.binding("/old")
        checks = self.report()
        self.assertEqual("failed", checks["binding"])
        self.assertEqual("not_run", checks["analyzer"])
        self.generation.assert_not_called()
        self.client.initialize.assert_not_called()

    def test_worker_failure_stops_before_lookup(self):
        checks = self.report(worker_result=subprocess.CalledProcessError(1, "internal details"))
        self.generation.assert_called_once_with(self.root, trust_project_code=True)
        self.assertEqual("fresh", checks["symfony_wiring"])
        self.assertEqual("failed", checks["analyzer"])
        self.assertEqual("not_run", checks["symbol"])

    def test_refresh_during_a_successful_lookup_invalidates_the_result(self):
        self.generation.side_effect = ["initial", "changed"]
        resolved = response('[{"kind":"Method","name_path":"App/Example/run","relative_path":"Example.php"}]')
        checks = self.report(self.active, self.overview, resolved)
        self.assertEqual("stale_or_unavailable", checks["symfony_wiring"])
        self.assertEqual("resolved", checks["symbol"])

    def test_inactive_server_and_empty_overview_do_not_report_a_missing_method(self):
        inactive = response("Active language servers: [].\nSession ID is 'test'.")
        for inputs, expected in [([inactive], "inactive"), ([self.active, response("{}")], "failed")]:
            with self.subTest(status=expected):
                checks = self.report(*inputs)
                self.assertEqual("started", checks["launcher"])
                self.assertEqual(expected, checks["language_server"])
                self.assertEqual("not_run", checks["symbol"])

    def test_only_a_valid_empty_lookup_reports_a_missing_method(self):
        wrong = response('[{"kind":"Method","name_path":"Example/run","relative_path":"Other.php"}]')
        for result, expected in [(response("[]"), "missing"), (response("internal details", error=True), "failed"),
                                 (wrong, "failed")]:
            with self.subTest(result=result):
                checks = self.report(self.active, self.overview, result)
                self.assertEqual("symple-php", checks["language_server"])
                self.assertEqual(expected, checks["symbol"])
