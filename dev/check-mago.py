#!/usr/bin/env python3
"""Run Docker Mago CLI and Serena language-server provider checks (Python stdlib, zero uv/mcp)."""
from __future__ import annotations

import argparse
import asyncio
from contextlib import asynccontextmanager
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

REPOSITORY = Path(__file__).resolve().parents[1]
DEV_DIR = Path(__file__).resolve().parent
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))

from conf_graph import load_config_graph  # noqa: E402

_RUNTIME_CONF = load_config_graph(REPOSITORY).data("conf.harness.runtime")
_TIMEOUTS = _RUNTIME_CONF["timeouts"]
LAUNCHER = REPOSITORY / str(_RUNTIME_CONF["paths"]["launcher_mago"])
_SESSION_CHARS = frozenset("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-")


def pinned_mago_version(root: Path = REPOSITORY) -> str:
    manifest = json.loads((root / "composer.json").read_text(encoding="utf-8"))
    return str(manifest["require"]["carthage-software/mago"])


def _extract_repl_session(instructions: str) -> str | None:
    """Zero-regex extractor for Serena's REPL session id from initial_instructions."""
    for line in instructions.splitlines():
        low = line.lower()
        idx = low.find("session")
        while idx != -1:
            window = line[idx:idx + 64]
            for quote in ("`", "'", '"'):
                q1 = window.find(quote)
                if q1 == -1:
                    continue
                q2 = window.find(quote, q1 + 1)
                if q2 > q1 + 1:
                    candidate = window[q1 + 1:q2]
                    if all(ch in _SESSION_CHARS for ch in candidate):
                        return candidate
            idx = low.find("session", idx + 7)
    return None


class StdioMcpClient:
    """Minimal Python stdlib newline-delimited JSON-RPC 2.0 MCP client over stdio."""

    def __init__(self, proc: asyncio.subprocess.Process) -> None:
        self._proc = proc
        self._next_id = 0

    async def _send(self, message: dict) -> None:
        assert self._proc.stdin is not None
        self._proc.stdin.write((json.dumps(message, separators=(",", ":")) + "\n").encode("utf-8"))
        await self._proc.stdin.drain()

    async def _request(self, method: str, params: dict) -> dict:
        assert self._proc.stdout is not None
        self._next_id += 1
        req_id = self._next_id
        await self._send({"jsonrpc": "2.0", "id": req_id, "method": method, "params": params})
        while True:
            raw = await self._proc.stdout.readline()
            if not raw:
                stderr = ""
                if self._proc.stderr is not None:
                    stderr = (await self._proc.stderr.read()).decode("utf-8", errors="replace")[-2000:]
                raise RuntimeError(f"MCP server closed stdout waiting for {method}: {stderr}")
            line = raw.decode("utf-8", errors="replace").strip()
            if not line.startswith("{"):
                continue
            try:
                msg = json.loads(line)
            except json.JSONDecodeError:
                continue
            if msg.get("id") != req_id:
                continue
            if "error" in msg:
                raise RuntimeError(f"MCP JSON-RPC error for {method}: {msg['error']}")
            return msg.get("result", {})

    async def initialize(self) -> None:
        await self._request(
            "initialize",
            {
                "protocolVersion": "2024-11-05",
                "capabilities": {},
                "clientInfo": {"name": "symple-check-mago", "version": "1.0"},
            },
        )
        await self._send({"jsonrpc": "2.0", "method": "notifications/initialized"})

    async def call_tool(self, name: str, arguments: dict, *, allow_error: bool = False) -> str:
        result = await self._request("tools/call", {"name": name, "arguments": arguments})
        items = result.get("content", [])
        text = "\n".join(str(item.get("text", "")) for item in items if isinstance(item, dict) and item.get("type") == "text")
        if result.get("isError") and not allow_error:
            raise RuntimeError(text or f"MCP tool {name} returned error")
        return text


@asynccontextmanager
async def provider_session(launcher: Path, root: Path):
    env = {
        **{k: v for k, v in os.environ.items() if k in ("PATH", "HOME", "USER", "TMPDIR", "SYMPLE_MAGO_IMAGE", "DOCKER_HOST", "DOCKER_CONTEXT")},
    }
    proc = await asyncio.create_subprocess_exec(
        str(launcher), "--trust-project-code", "serena",
        cwd=str(root),
        env=env,
        stdin=asyncio.subprocess.PIPE,
        stdout=asyncio.subprocess.PIPE,
        stderr=asyncio.subprocess.PIPE,
        limit=16 * 1024 * 1024,
    )
    client = StdioMcpClient(proc)
    try:
        await client.initialize()
        instructions = await client.call_tool("initial_instructions", {})
        session_id = _extract_repl_session(instructions)
        if not session_id:
            raise RuntimeError("Serena returned no REPL session")

        async def repl(code: str, *, allow_error: bool = False) -> str:
            return await client.call_tool("serena_repl", {"session": session_id, "code": code}, allow_error=allow_error)

        await repl("import json")
        yield repl
    finally:
        if proc.stdin is not None and not proc.stdin.is_closing():
            proc.stdin.close()
        try:
            await asyncio.wait_for(proc.wait(), timeout=10)
        except TimeoutError:
            proc.terminate()
            try:
                await asyncio.wait_for(proc.wait(), timeout=5)
            except TimeoutError:
                proc.kill()
                await proc.wait()


def analyze(launcher: Path, cwd: Path, *sources: str) -> tuple[int, dict[str, set[tuple[str, int]]]]:
    report = subprocess.run(
        [launcher, "--trust-project-code", "analyze", "--reporting-format", "json", *sources],
        cwd=cwd, capture_output=True, text=True, timeout=int(_TIMEOUTS["mago_analyze_seconds"]),
    )
    assert report.returncode in (0, 1), (report.returncode, report.stderr)
    diagnostics: dict[str, set[tuple[str, int]]] = {}
    for issue in json.loads(report.stdout)["issues"]:
        for annotation in issue["annotations"]:
            if annotation["kind"] == "Primary":
                span = annotation["span"]
                diagnostics.setdefault(span["file_id"]["name"], set()).add((issue["code"], span["start"]["line"] - 1))
    return report.returncode, diagnostics


def references(graph: dict, owner: str, member: str) -> dict[str, set[str]]:
    if not isinstance(graph, dict) or not isinstance(graph.get("references"), list):
        raise AssertionError("Native graph is malformed")
    source = graph.get("source", {})
    if source.get("symbol", "").lower() != owner.lower() or source.get("member") != member:
        raise AssertionError("Native graph belongs to another source symbol")
    result: dict[str, set[str]] = {}
    for edge in graph["references"]:
        target = edge.get("target", {}).get("symbol")
        if isinstance(target, str):
            result.setdefault(edge.get("kind", "").lower(), set()).add(target.lower())
    return result


def _flatten_diagnostics(grouped: dict, path: str) -> list[dict]:
    return [issue for groups in grouped.get(path, {}).values() for group in groups.values() for issue in group]


def assert_stale_refusal(outcome: dict) -> None:
    """Prove a stale-preparation probe actually RAISED a staleness/preparation error."""
    if not isinstance(outcome, dict) or outcome.get("raised") is not True:
        raise AssertionError(f"Stale preparation probe did not raise an error: {outcome!r}")
    message = str(outcome.get("error") or outcome.get("text") or "").lower()
    if "stale" not in message and "prepare" not in message:
        raise AssertionError(f"Stale preparation probe raised unrelated error (expected staleness/prepare): {outcome!r}")


async def _probe_repl_expression(repl, expr_code: str) -> dict:
    wrapped = (
        "__symple_probe = None\n"
        "try:\n"
        f"    __symple_probe = {{'raised': False, 'error': None, 'value': ({expr_code})}}\n"
        "except Exception as __symple_exc:\n"
        "    __symple_probe = {'raised': True, 'exception_type': type(__symple_exc).__name__, 'error': str(__symple_exc)}\n"
        "json.dumps(__symple_probe)"
    )
    raw = await repl(wrapped, allow_error=True)
    try:
        decoded = json.loads(raw)
        if isinstance(decoded, dict) and isinstance(decoded.get("raised"), bool):
            decoded["text"] = raw
            return decoded
    except Exception:
        pass
    return {"raised": True, "exception_type": "McpToolError", "error": raw, "text": raw}


async def check_consumer(launcher: Path = LAUNCHER) -> None:
    """Standalone Mago CLI + format + twig:lint + Serena LSP smoke check (zero Symfony consumer)."""
    mago_ver = pinned_mago_version()
    with tempfile.TemporaryDirectory() as directory:
        root = Path(directory)
        (root / "composer.json").write_text("{}\n")
        (root / "src").mkdir()
        missing = subprocess.run([launcher, "--trust-project-code", "check"], cwd=root, capture_output=True, text=True, timeout=60)
        assert missing.returncode != 0 and "mago.toml" in missing.stderr, missing
        (root / "mago.toml").write_text(f'version = "{mago_ver}"\nphp-version = "8.6"\n[source]\npaths = ["src"]\n')
        (root / "src/Receipt.php").write_text(
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class Receipt\n{\n"
            "    public function total(): int\n    {\n        return 3;\n    }\n}\n"
        )
        (root / ".serena").mkdir()
        settings = root / ".serena/project.yml"
        existing = "project_name: consumer\nlanguage_servers: [php]\n"
        settings.write_text(existing)
        subprocess.run([launcher, "--trust-project-code", "check"], cwd=root, check=True, timeout=60)

        unformatted = root / "src/FormattingProbe.php"
        unformatted.write_text("<?php\nnamespace Demo;final class FormattingProbe{public function value():int{return 7;}}\n")
        before = unformatted.read_bytes()
        assert subprocess.run([launcher, "--trust-project-code", "format", "--check", "src/FormattingProbe.php"], cwd=root, capture_output=True, timeout=60).returncode == 1
        assert unformatted.read_bytes() == before
        subprocess.run([launcher, "--trust-project-code", "format", "src/FormattingProbe.php"], cwd=root, check=True, timeout=60)
        subprocess.run([launcher, "--trust-project-code", "format", "--check", "src/FormattingProbe.php"], cwd=root, check=True, timeout=60)

        (root / "templates").mkdir()
        twig = root / "templates/acceptance.html.twig"
        twig.write_text("{% if %}invalid{% endif %}\n")
        assert subprocess.run([launcher, "--trust-project-code", "twig:lint", "templates/acceptance.html.twig"], cwd=root, capture_output=True, timeout=60).returncode == 1
        twig.write_text("<span>{{ 'ready' }}</span>\n")
        subprocess.run([launcher, "--trust-project-code", "twig:lint", "templates/acceptance.html.twig"], cwd=root, check=True, timeout=60)

        (root / "src/Broken.php").write_text('<?php\nfunction broken(): int { return "wrong"; }\n')
        status, by_file = analyze(launcher, root, "src/Broken.php")
        errors = by_file.get("src/Broken.php", set())
        assert status == 1 and ("invalid-return-statement", 1) in errors, (status, errors)

        async with asyncio.timeout(90), provider_session(launcher, root) as repl:
            sym = json.loads(await repl("s.lsp.find_symbol('total', relative_path='src/Receipt.php', include_body=True)"))
            assert any(s["relative_path"] == "src/Receipt.php" and "return 3;" in s["body"] for s in sym), sym
            diag = json.loads(await repl("s.lsp.get_diagnostics_for_file('src/Broken.php')"))
            reported = {(i["code"], i["range"]["start"]["line"]) for i in _flatten_diagnostics(diag, "src/Broken.php") if i["source"] == "mago"}
            assert errors <= reported, (errors, reported)
        assert settings.read_text() == existing
    print("Standalone Mago CLI, formatting, Twig lint, and Serena LSP smoke check passed.")


async def check_installed(launcher: Path, root: Path) -> None:
    """Verify real Docker Mago + Serena + Symfony composite LSP inside an installed archive consumer."""
    php = os.environ.get("PHP_BIN", "php")
    for args in (["analyze", "src/Kernel.php"], ["serena"]):
        refused = subprocess.run([launcher, *args], cwd=root, capture_output=True, text=True, timeout=30)
        assert refused.returncode == 2 and "--trust-project-code" in refused.stderr, (refused.returncode, refused.stderr)

    directory = root / "src/SympleProviderAcceptance"
    directory.mkdir()
    configuration = root / "config/packages/symple_provider_acceptance.yaml"
    owner = r"App\SympleProviderAcceptance\Consumer"
    interface = r"App\SympleProviderAcceptance\Contract"
    concrete = r"App\SympleProviderAcceptance\LocalGateway"
    replacement = r"App\SympleProviderAcceptance\AlternateGateway"
    source = "src/SympleProviderAcceptance/RepairProbe.php"
    graph_path = "src/SympleProviderAcceptance/Consumer.php"
    for name, content in {
        "Contract.php": "<?php\nnamespace App\\SympleProviderAcceptance;\ninterface Contract { public function fee(): int; }\n",
        "LocalGateway.php": "<?php\nnamespace App\\SympleProviderAcceptance;\nfinal class LocalGateway implements Contract { public function fee(): int { return 3; } }\n",
        "AlternateGateway.php": "<?php\nnamespace App\\SympleProviderAcceptance;\nfinal class AlternateGateway implements Contract { public function fee(): int { return 5; } }\n",
        "Consumer.php": "<?php\nnamespace App\\SympleProviderAcceptance;\nfinal class Consumer { public function __construct(private Contract $gateway) {} public function total(): int { return $this->gateway->fee(); } }\n",
        "RepairProbe.php": "<?php\nnamespace App\\SympleProviderAcceptance;\nfinal class RepairProbe { public const CUSTOMIZATION = 'keep-project-value'; public function total(): int { return 'wrong'; } }\n",
    }.items():
        (directory / name).write_text(content)
    configuration.write_text(f"services:\n  {interface}:\n    alias: {concrete}\n    public: true\n")
    settings = root / ".serena/project.yml"
    settings.parent.mkdir(exist_ok=True)
    previous_settings = settings.read_bytes() if settings.exists() else None
    settings.write_text("project_name: application-owned\nlanguage_servers: [php]\n")
    saved_config = (root / ".symple/mago/config.toml").read_bytes()

    def prepare() -> str:
        res = subprocess.run([php, "vendor/bin/symple", "prepare", "--trust-project-code", "--format=json"],
                             cwd=root, text=True, capture_output=True, timeout=120)
        payload = json.loads(res.stdout)
        if res.returncode != 0 or payload.get("data", {}).get("state") != "ready":
            raise RuntimeError("Consumer prepare failed: " + res.stdout[-2000:] + res.stderr[-2000:])
        return payload["data"]["preparation_id"]

    def verify_method(method: str = "RepairProbe/total", *, wiring: str = "fresh", lookup: str = "resolved") -> None:
        with tempfile.TemporaryDirectory() as index:
            env = dict(os.environ, GIT_DIR=index, GIT_WORK_TREE=str(root))
            subprocess.run(["git", "init", "--quiet"], cwd=root, env=env, check=True)
            subprocess.run(["git", "add", "--", source], cwd=root, env=env, check=True)
            res = subprocess.run([launcher, "--trust-project-code", "verify", source, method],
                                 cwd=root, env=env, text=True, capture_output=True, timeout=300)
        report = json.loads(res.stdout)
        assert res.returncode == (0 if lookup == "resolved" else 2), report
        assert report["checks"]["symfony_wiring"] == wiring and report["checks"]["symbol"] == lookup, report

    graph_code = f"json.dumps(s.lsp.get_symbol_references({graph_path!r}, {owner!r}, '__construct'))"
    ctrl_rel = "src/Controller/SympleCompositeProbeController.php"
    twig_rel = "templates/symple_composite_probe.html.twig"
    yaml_rel = "config/packages/symple_yaml_probe.yaml"

    try:
        # 1. Unprepared native identity + facade surface + zero-regex REPL check.
        native_cfg = subprocess.check_output(
            [php, "-r", r"require 'vendor/autoload.php'; echo \Minspec\Symple\Preparation\PreparationSnapshot::configurationFiles()['.symple/mago/config.toml'];"],
            cwd=root, timeout=30,
        )
        (root / ".symple/mago/config.toml").write_bytes(native_cfg)
        async with asyncio.timeout(240), provider_session(launcher, root) as repl:
            identity = json.loads(await repl(
                "json.dumps({"
                "'patched_base': hasattr(__import__('serena.repl.api.lsp_api', fromlist=['LspApi']).LspApi, 'get_symbol_references'),"
                "'backend_key': __import__('serena.language_backend', fromlist=['LanguageBackendRegistry']).LanguageBackendRegistry.get_instance().resolve('symple-mago').get_key(),"
                "'composite_key': __import__('solidlsp.ls_config', fromlist=['LanguageServerRegistry']).LanguageServerRegistry.get_instance().resolve('symple-php').get_key(),"
                "'has_facades': all(hasattr(s, n) for n in ('symfony', 'docs', 'ast', 'intel')),"
                "'has_regex': hasattr(s.fs, 'search_for_pattern') or hasattr(s.edit, 'replace_in_files'),"
                "})"
            ))
            assert identity == {"patched_base": False, "backend_key": "symple-mago", "composite_key": "symple-php", "has_facades": True, "has_regex": False}, identity
            unprepared = references(json.loads(await repl(graph_code)), owner, "__construct")
            assert interface.lower() in unprepared.get("signature", set()) and concrete.lower() not in unprepared.get("body", set())

        # 2. Prepare, verify fresh launcher probe, and exercise enriched DI + facades + repair + stale refusal.
        gen = prepare()
        registration = json.loads(subprocess.check_output(
            [launcher, "--trust-project-code", "extension", "list", "--json"], cwd=root, timeout=60,
        ))
        assert any(
            plugin["identifier"] == "byte-kitsune/symfony-wiring" and plugin["enabled"]
            for extension in registration["extensions"] for plugin in extension["analyzer-plugins"]
        ), registration
        verify_method()
        status, diags = analyze(launcher, root, source)
        expected = diags.get(source, set())
        assert status == 1 and any(code == "invalid-return-statement" for code, _ in expected), (status, diags)

        async with asyncio.timeout(300), provider_session(launcher, root) as repl:
            enriched = references(json.loads(await repl(graph_code)), owner, "__construct")
            assert concrete.lower() in enriched.get("body", set()) and replacement.lower() not in enriched.get("body", set())
            svc = json.loads(await repl(f"json.dumps(s.symfony.resolve_service({interface!r}))"))
            assert svc["resolved_class"] == concrete and svc["alias_chain"] == [interface, concrete], svc

            # Smoke all Python domain facades live inside the container without duplicating PHPUnit logic.
            assert json.loads(await repl("json.dumps(s.docs.list())"))["total"] >= 1
            assert json.loads(await repl("json.dumps(s.ast.php(kind='method', attribute='Route'))"))["total"] >= 1
            briefing = json.loads(await repl("json.dumps(s.intel.briefing())"))
            assert briefing["complete"] is True and briefing["ecosystem"]["symfony_version"], briefing
            capabilities = json.loads(await repl("json.dumps(s.intel.capabilities())"))
            assert capabilities["refactor"]["rename-route"] == "cross_layer_ast", capabilities
            dev_ctrl = "src/Controller/DevelopmentController.php"
            buf_src = (root / dev_ctrl).read_text().replace("development_home", "development_landing")
            sha_before = hashlib.sha256((root / dev_ctrl).read_bytes()).hexdigest()
            overlay = json.loads(await repl(f"json.dumps(s.intel.overlay(buffers={{{dev_ctrl!r}: {buf_src!r}}}))"))
            assert "buffer" in overlay["planes"] and any(f["category"] == "plane_drift" for f in overlay["findings"]), overlay
            impact = json.loads(await repl(f"json.dumps(s.intel.impact('route:development_landing', buffers={{{dev_ctrl!r}: {buf_src!r}}}))"))
            assert impact["resolution"]["resolved_id"] == "route:development_landing", impact
            assert hashlib.sha256((root / dev_ctrl).read_bytes()).hexdigest() == sha_before

            # Serena LSP diagnostics + live edit + stale refusal + refresh.
            sym_diags = _flatten_diagnostics(json.loads(await repl(f"s.lsp.get_diagnostics_for_symbol('RepairProbe/total', reference_file={source!r})")), source)
            assert any(i["code"] == "invalid-return-statement" for i in sym_diags), sym_diags
            await repl(f"s.edit.replace_content({source!r}, \"return 'wrong';\", 'return 4;', 'literal')")
            configuration.write_text(configuration.read_text().replace(concrete, replacement))
            assert_stale_refusal(await _probe_repl_expression(repl, graph_code))
            assert_stale_refusal(await _probe_repl_expression(repl, f"s.symfony.resolve_service({interface!r})"))
            await asyncio.to_thread(verify_method, wiring="stale_or_unavailable", lookup="not_run")
            renewed = await asyncio.to_thread(prepare)
            assert renewed != gen
            refreshed = references(json.loads(await repl(graph_code)), owner, "__construct")
            assert replacement.lower() in refreshed.get("body", set()) and concrete.lower() not in refreshed.get("body", set())

            # Composite Mago + Symfony LSP diagnostics (UTF-16 non-BMP emoji, Twig, YAML, fail-closed missing binary).
            (root / ctrl_rel).write_text(
                "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Controller;\n\n"
                "use Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController;\n"
                "use Symfony\\Component\\HttpFoundation\\Response;\n"
                "use Symfony\\Component\\Routing\\Attribute\\Route;\n\n"
                "final class SympleCompositeProbeController extends AbstractController\n{\n"
                "    #[Route('/symple-composite-probe', name: 'app_symple_composite_probe')]\n"
                "    public function probe(): Response\n    {\n"
                "        $u = '🚀' . $this->generateUrl('app_symple_missing_route');\n"
                "        return $u;\n    }\n}\n",
                encoding="utf-8",
            )
            (root / twig_rel).write_text("<a href=\"{{ path('app_symple_missing_route') }}\">🚀</a>\n", encoding="utf-8")
            await asyncio.to_thread(prepare)
            await repl("s.lsp.restart_language_server()")

            ctrl_issues = _flatten_diagnostics(json.loads(await repl(f"s.lsp.get_diagnostics_for_file({ctrl_rel!r})")), ctrl_rel)
            assert any(i["source"] == "mago" and i["code"] == "invalid-return-statement" for i in ctrl_issues), ctrl_issues
            route_issue = next(i for i in ctrl_issues if i["source"] == "symfony" and i["code"] == "route.not_found")
            ctrl_line = (root / ctrl_rel).read_text(encoding="utf-8").splitlines()[route_issue["range"]["start"]["line"]]
            assert ctrl_line[route_issue["range"]["start"]["character"]:route_issue["range"]["end"]["character"]] == "app_symple_missing_route"

            (root / yaml_rel).write_text(
                "services:\n    app.yaml_probe:\n        class: App\\Controller\\DevelopmentController\n        arguments:\n            - '%app.missing_yaml_param%'\n",
                encoding="utf-8",
            )
            proj = json.loads(await repl(f"json.dumps(s.symfony.diagnose_project([{twig_rel!r}, {yaml_rel!r}]))"))
            assert proj["complete"] is True and {(d["path"], d["code"]) for d in proj["diagnostics"]} >= {(twig_rel, "route.not_found"), (yaml_rel, "parameter.not_found")}, proj
            (root / yaml_rel).unlink(missing_ok=True)

            await repl(f"s.edit.replace_content({ctrl_rel!r}, 'app_symple_missing_route', 'app_symple_composite_probe', 'literal')")
            await repl(f"s.edit.replace_content({twig_rel!r}, 'app_symple_missing_route', 'app_symple_composite_probe', 'literal')")
            assert_stale_refusal(await _probe_repl_expression(repl, "s.symfony.graph_summary()"))
            await asyncio.to_thread(prepare)

            sf_cli = subprocess.run([launcher, "--trust-project-code", "symfony-check", "--format=json", ctrl_rel, twig_rel], cwd=root, text=True, capture_output=True, timeout=120)
            assert sf_cli.returncode == 0 and json.loads(sf_cli.stdout)["diagnostics"] == [], (sf_cli.returncode, sf_cli.stdout)

            unavail = json.loads(await repl(
                "import os\nos.environ['SYMFONY_LSP_BINARY'] = '/nonexistent/symfony-lsp'\n"
                "try:\n    err = None\n    try:\n"
                f"        s.lsp.get_diagnostics_for_file({ctrl_rel!r})\n"
                "    except Exception as exc:\n        err = str(exc)\n"
                f"    rep = s.symfony.get_file_diagnostics({ctrl_rel!r})\n"
                "finally:\n    os.environ.pop('SYMFONY_LSP_BINARY', None)\n"
                "json.dumps({'err': err, 'complete': rep['complete'], 'state': {p['provider']: p['state'] for p in rep['providers']}['symfony']})"
            ))
            assert unavail["err"] and "unavailable" in unavail["err"].lower() and unavail["complete"] is False and unavail["state"] == "unavailable", unavail

        status, fixed = analyze(launcher, root, source)
        assert status == 0 and not fixed.get(source), (status, fixed)
        runtime = subprocess.check_output(
            [php, "-r", r"require 'vendor/autoload.php'; echo json_encode([(new \App\SympleProviderAcceptance\RepairProbe())->total(), \App\SympleProviderAcceptance\RepairProbe::CUSTOMIZATION]);"],
            cwd=root, text=True, timeout=30,
        )
        assert json.loads(runtime) == [4, "keep-project-value"]
        assert settings.read_text() == "project_name: application-owned\nlanguage_servers: [php]\n"
        print("Installed consumer providers: Mago, Serena, composite Symfony LSP, UTF-16, fail-closed completeness & refresh passed.")
    finally:
        shutil.rmtree(directory, ignore_errors=True)
        configuration.unlink(missing_ok=True)
        for rel in (ctrl_rel, twig_rel, yaml_rel):
            (root / rel).unlink(missing_ok=True)
        shutil.rmtree(root / "var/symfony-lsp", ignore_errors=True)
        (root / ".symple/mago/config.toml").write_bytes(saved_config)
        if previous_settings is None:
            settings.unlink(missing_ok=True)
        else:
            settings.write_bytes(previous_settings)
        prepare()


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--application", type=Path, help="Prepared disposable archive consumer")
    parser.add_argument("--launcher", type=Path, help="Installed consumer launcher; requires --application")
    args = parser.parse_args(argv)
    if args.launcher and not args.application:
        parser.error("--launcher requires --application")
    launcher = ((args.launcher or args.application / "vendor/bin/symple-mago") if args.application else LAUNCHER).resolve()
    expected_version = f"mago {pinned_mago_version()}"
    for provider in ("cli", "serena"):
        version = subprocess.check_output([launcher, "version", provider], text=True, timeout=30).strip()
        assert version == expected_version, (provider, version, expected_version)
    if args.application:
        asyncio.run(check_installed(launcher, args.application.resolve()))
    else:
        asyncio.run(check_consumer(launcher))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
