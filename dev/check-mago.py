# /// script
# requires-python = ">=3.11"
# dependencies = ["mcp==2.3.0"]
# ///
"""Run the Mago and Serena checks for a disposable consumer or prepared archive application."""
import argparse
import asyncio
from contextlib import asynccontextmanager
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile

from mcp import ClientSession, StdioServerParameters
from mcp.client.stdio import stdio_client

REPOSITORY = Path(__file__).resolve().parents[1]
LAUNCHER = REPOSITORY / "bin/symple-mago"


def analyze(launcher: Path, cwd: Path, *sources: str) -> tuple[int, dict[str, set[tuple[str, int]]]]:
    report = subprocess.run([launcher, "--trust-project-code", "analyze", "--reporting-format", "json", *sources], cwd=cwd,
                            capture_output=True, text=True, timeout=90)
    assert report.returncode in (0, 1), (report.returncode, report.stderr)
    diagnostics = {}
    for issue in json.loads(report.stdout)["issues"]:
        for annotation in issue["annotations"]:
            if annotation["kind"] == "Primary":
                span = annotation["span"]
                # Since Mago 1.61.0 the JSON report numbers lines from 1; keep the language server's count from 0.
                diagnostics.setdefault(span["file_id"]["name"], set()).add((issue["code"], span["start"]["line"] - 1))
    return report.returncode, diagnostics


async def check_language_server(launcher: Path, cwd: Path, symbols: list[tuple[str, str, str]], source: str,
                                expected: set[tuple[str, int]]) -> None:
    params = StdioServerParameters(command=str(launcher), args=["--trust-project-code", "serena"], cwd=cwd,
                                  env={k: os.environ[k] for k in ("SYMPLE_MAGO_IMAGE", "DOCKER_HOST", "DOCKER_CONTEXT") if k in os.environ})
    async with stdio_client(params) as streams, ClientSession(*streams) as client:
        await client.initialize()

        async def call(tool, arguments):
            result = await client.call_tool(tool, arguments)
            text = "\n".join(item.text for item in result.content if item.type == "text")
            if result.is_error:
                raise RuntimeError(text)
            return text

        instructions = await call("initial_instructions", {})
        match = re.search(r"session(?:\s+id)?[^\n]{0,40}?[`'\"]([a-zA-Z0-9_-]+)[`'\"]", instructions, re.I)
        if not match:
            raise RuntimeError("Serena returned no REPL session")

        async def repl(code):
            return await call("serena_repl", {"session": match[1], "code": code})

        for path, name, body in symbols:
            result = json.loads(await repl(f"s.lsp.find_symbol({name!r}, relative_path={path!r}, include_body=True)"))
            assert any(symbol["relative_path"] == path and body in symbol["body"] for symbol in result), (path, name, result)
        result = json.loads(await repl(f"s.lsp.get_diagnostics_for_file({source!r})"))
        reported = {(issue["code"], issue["range"]["start"]["line"])
                    for groups in result.get(source, {}).values() for group in groups.values()
                    for issue in group if issue["source"] == "mago"}
        assert expected <= reported, (source, "missing from Serena", sorted(expected - reported))
        print(f"{source}: {len(expected)} distinct CLI diagnostic codes and lines matched Serena.")


async def check_consumer(launcher: Path = LAUNCHER):
    with tempfile.TemporaryDirectory() as directory:
        root = Path(directory)
        (root / "composer.json").write_text("{}\n")
        (root / "src").mkdir()
        missing = subprocess.run([launcher, "--trust-project-code", "check"], cwd=root, capture_output=True, text=True, timeout=60)
        assert missing.returncode != 0 and "mago.toml" in missing.stderr, missing
        (root / "mago.toml").write_text('version = "1.61.0"\nphp-version = "8.4"\n[source]\npaths = ["src"]\n')
        empty = subprocess.run([launcher, "--trust-project-code", "check"], cwd=root, capture_output=True, text=True, timeout=60)
        assert empty.returncode != 0 and "no files" in empty.stderr, empty
        (root / "src/Receipt.php").write_text(
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class Receipt\n{\n"
            "    public function total(): int\n    {\n        return 3;\n    }\n}\n")
        (root / ".serena").mkdir()
        settings = root / ".serena/project.yml"
        existing = "project_name: consumer\nlanguage_servers: [php]\n"
        settings.write_text(existing)
        subprocess.run([launcher, "--trust-project-code", "check"], cwd=root, check=True, timeout=60)
        unformatted = root / "src/FormattingProbe.php"
        unformatted.write_text("<?php\nnamespace Demo;final class FormattingProbe{public function value():int{return 7;}}\n")
        before_format = unformatted.read_bytes()
        preview = subprocess.run([launcher, "--trust-project-code", "format", "--check", "src/FormattingProbe.php"], cwd=root,
                                 capture_output=True, text=True, timeout=60)
        assert preview.returncode == 1 and unformatted.read_bytes() == before_format, preview
        subprocess.run([launcher, "--trust-project-code", "format", "src/FormattingProbe.php"], cwd=root, check=True, timeout=60)
        assert unformatted.read_bytes() != before_format, "Formatting did not change the unformatted source"
        subprocess.run([launcher, "--trust-project-code", "format", "--check", "src/FormattingProbe.php"], cwd=root, check=True, timeout=60)
        templates = root / "templates"
        templates.mkdir()
        twig = templates / "acceptance.html.twig"
        twig.write_text("{% if %}invalid{% endif %}\n")
        invalid_twig = subprocess.run([launcher, "--trust-project-code", "twig:lint", str(twig.relative_to(root))], cwd=root,
                                      capture_output=True, text=True, timeout=60)
        assert invalid_twig.returncode == 1, (invalid_twig.returncode, invalid_twig.stdout, invalid_twig.stderr)
        twig.write_text("<span>{{ 'ready' }}</span>\n")
        subprocess.run([launcher, "--trust-project-code", "twig:lint", str(twig.relative_to(root))], cwd=root, check=True, timeout=60)
        (root / "src/Broken.php").write_text('<?php\nfunction broken(): int { return "wrong"; }\n')
        status, by_file = analyze(launcher, root, "src/Broken.php")
        errors = by_file.get("src/Broken.php", set())
        assert status == 1 and ("invalid-return-statement", 1) in errors, (status, errors)
        async with asyncio.timeout(90):
            await check_language_server(launcher, root, [("src/Receipt.php", "total", "return 3;")], "src/Broken.php", errors)
        assert settings.read_text() == existing
    print("Passed Mago checks, CLI and Serena diagnostics, symbol lookup and consumer settings preservation.")


@asynccontextmanager
async def provider_session(launcher: Path, root: Path):
    params = StdioServerParameters(command=str(launcher), args=["--trust-project-code", "serena"],
                                  cwd=root, env={name: os.environ[name] for name in
                                  ("SYMPLE_MAGO_IMAGE", "DOCKER_HOST", "DOCKER_CONTEXT") if name in os.environ})
    async with stdio_client(params) as streams, ClientSession(*streams) as client:
        await client.initialize()

        async def tool(name, arguments, *, allow_error=False):
            response = await client.call_tool(name, arguments)
            text = "\n".join(item.text for item in response.content if item.type == "text")
            if response.is_error and not allow_error:
                raise RuntimeError(text)
            return text

        instructions = await tool("initial_instructions", {})
        session = re.search(r"session(?:\s+id)?[^\n]{0,40}?[\x60'\"]([a-zA-Z0-9_-]+)[\x60'\"]", instructions, re.I)
        if not session:
            raise RuntimeError("Installed Serena returned no REPL session")

        async def repl(code, *, allow_error=False):
            return await tool("serena_repl", {"session": session[1], "code": code}, allow_error=allow_error)

        await repl("import json")
        yield repl


def references(graph: dict, owner: str, member: str) -> dict[str, set[str]]:
    if not isinstance(graph, dict) or not isinstance(graph.get("references"), list):
        raise AssertionError("The native graph is malformed")
    source = graph.get("source", {})
    if source.get("symbol", "").lower() != owner.lower() or source.get("member") != member:
        raise AssertionError("The native graph belongs to another source symbol")
    result = {}
    for edge in graph["references"]:
        target = edge.get("target", {}).get("symbol")
        if isinstance(target, str):
            result.setdefault(edge.get("kind", "").lower(), set()).add(target.lower())
    return result


async def check_installed(launcher: Path, root: Path) -> None:
    """Qualify the installed archive, real Symfony wiring and writable Serena together."""
    php = os.environ.get("PHP_BIN", "php")
    for arguments in (["analyze", "src/Controller/SympleAcceptanceController.php"],
                      ["serena"]):
        refused = subprocess.run([launcher, *arguments], cwd=root, capture_output=True, text=True, timeout=30)
        assert refused.returncode == 2 and "--trust-project-code" in refused.stderr, (refused.returncode, refused.stderr)
    directory = root / "src/SympleProviderAcceptance"
    if directory.exists():
        raise RuntimeError("The provider acceptance directory already belongs to the application")
    directory.mkdir()
    configuration = root / "config/packages/symple_provider_acceptance.yaml"
    if configuration.exists():
        raise RuntimeError("The provider acceptance configuration already belongs to the application")
    owner = r"App\SympleProviderAcceptance\Consumer"
    interface = r"App\SympleProviderAcceptance\Contract"
    concrete = r"App\SympleProviderAcceptance\LocalGateway"
    replacement = r"App\SympleProviderAcceptance\AlternateGateway"
    source = "src/SympleProviderAcceptance/RepairProbe.php"
    graph_path = "src/SympleProviderAcceptance/Consumer.php"
    files = {
        "Contract.php": "<?php\nnamespace App\\SympleProviderAcceptance;\ninterface Contract { public function fee(): int; }\n",
        "LocalGateway.php": "<?php\nnamespace App\\SympleProviderAcceptance;\nfinal class LocalGateway implements Contract { public function fee(): int { return 3; } }\n",
        "AlternateGateway.php": "<?php\nnamespace App\\SympleProviderAcceptance;\nfinal class AlternateGateway implements Contract { public function fee(): int { return 5; } }\n",
        "Consumer.php": "<?php\nnamespace App\\SympleProviderAcceptance;\nfinal class Consumer { public function __construct(private Contract $gateway) {} public function total(): int { return $this->gateway->fee(); } }\n",
        "RepairProbe.php": "<?php\nnamespace App\\SympleProviderAcceptance;\nfinal class RepairProbe { public const CUSTOMIZATION = 'keep-project-value'; public function total(): int { return 'wrong'; } }\n",
    }
    for name, content in files.items():
        (directory / name).write_text(content)
    configuration.write_text("services:\n  " + interface + ":\n    alias: " + concrete + "\n    public: true\n")
    settings = root / ".serena/project.yml"
    settings.parent.mkdir(exist_ok=True)
    previous_settings = settings.read_bytes() if settings.exists() else None
    settings.write_text("project_name: application-owned\nlanguage_servers: [php]\n")
    saved_config = (root / ".symple/mago/config.toml").read_bytes()

    def prepare():
        result = subprocess.run([php, "vendor/bin/symple", "prepare", "--trust-project-code", "--format=json"],
                                cwd=root, text=True, capture_output=True, timeout=120)
        payload = json.loads(result.stdout)
        if result.returncode != 0 or payload.get("data", {}).get("state") != "ready":
            raise RuntimeError("Installed consumer preparation failed: " + result.stdout[-2000:] + result.stderr[-2000:])
        return payload["data"]["preparation_id"]

    def graph_code():
        return f"json.dumps(s.lsp.get_symbol_references({graph_path!r}, {owner!r}, '__construct'))"

    def verify_method(method="RepairProbe/total", *, wiring="fresh", lookup="resolved"):
        # The archive consumer has no Git metadata. Give the probe an isolated index.
        with tempfile.TemporaryDirectory() as index:
            env = dict(os.environ, GIT_DIR=index, GIT_WORK_TREE=str(root))
            subprocess.run(["git", "init", "--quiet"], cwd=root, env=env, check=True)
            subprocess.run(["git", "add", "--", source], cwd=root, env=env, check=True)
            result = subprocess.run([launcher, "--trust-project-code", "verify", source, method],
                                    cwd=root, env=env, text=True, capture_output=True, timeout=300)
        report = json.loads(result.stdout)
        checks = report["checks"]
        assert result.returncode == (0 if lookup == "resolved" else 2), report
        assert checks["symfony_wiring"] == wiring and checks["symbol"] == lookup, report
        if lookup == "resolved":
            assert checks["language_server"] == "symple-php" and checks["analyzer"] == "started", report
        assert report["file"] == source and report["method"] == method, report

    composite_controller = "src/Controller/SympleCompositeProbeController.php"
    composite_twig = "templates/symple_composite_probe.html.twig"
    yaml_probe = "config/packages/symple_yaml_probe.yaml"
    if (root / composite_controller).exists() or (root / composite_twig).exists() or (root / yaml_probe).exists():
        raise RuntimeError("The composite acceptance probe files already belong to the application")
    composite_controller_source = (
        "<?php\n\n"
        "declare(strict_types=1);\n\n"
        "namespace App\\Controller;\n\n"
        "use Symfony\\Bundle\\FrameworkBundle\\Controller\\AbstractController;\n"
        "use Symfony\\Component\\HttpFoundation\\Response;\n"
        "use Symfony\\Component\\Routing\\Attribute\\Route;\n\n"
        "final class SympleCompositeProbeController extends AbstractController\n"
        "{\n"
        "    #[Route('/symple-composite-probe', name: 'app_symple_composite_probe')]\n"
        "    public function probe(): Response\n"
        "    {\n"
        "        $url = '🚀' . $this->generateUrl('app_symple_missing_route');\n"
        "        return $url;\n"
        "    }\n"
        "}\n"
    )
    composite_twig_source = "<a href=\"{{ path('app_symple_missing_route') }}\">🚀 probe</a>\n"

    def flatten_diagnostics(grouped: dict, path: str) -> list[dict]:
        return [
            issue
            for groups in grouped.get(path, {}).values()
            for group in groups.values()
            for issue in group
        ]

    try:
        # Native control uses the public, inert configuration supplied by setup.
        native = subprocess.check_output([php, "-r",
            r"require 'vendor/autoload.php'; echo \Minspec\Symple\SymfonyPreparation::configurationFiles()['.symple/mago/config.toml'];"],
            cwd=root, timeout=30)
        (root / ".symple/mago/config.toml").write_bytes(native)
        async with asyncio.timeout(240), provider_session(launcher, root) as repl:
            identity_check = json.loads(await repl(
                "json.dumps({"
                "'patched_base': hasattr(__import__('serena.repl.api.lsp_api', fromlist=['LspApi']).LspApi, 'get_symbol_references'),"
                "'backend_key': __import__('serena.language_backend', fromlist=['LanguageBackendRegistry']).LanguageBackendRegistry.get_instance().resolve('symple-mago').get_key(),"
                "'composite_key': __import__('solidlsp.ls_config', fromlist=['LanguageServerRegistry']).LanguageServerRegistry.get_instance().resolve('symple-php').get_key(),"
                "'has_symbol_diags': hasattr(s.lsp, 'get_diagnostics_for_symbol'),"
                "'has_replace_lines': hasattr(s.edit, 'replace_lines'),"
                "'has_symfony_facade': hasattr(s, 'symfony') and all(hasattr(s.symfony, m) for m in ("
                "'graph_summary', 'search_nodes', 'node', 'neighbors', 'impact', "
                "'resolve_service', 'get_file_diagnostics', 'diagnose_project', 'check_status')) "
                "and not any(hasattr(s.symfony, m) for m in ('resolve_at_position', 'references_at_position', 'hover_at_position')),"
                "'has_docs_facade': hasattr(s, 'docs') and all(hasattr(s.docs, m) for m in ("
                "'list', 'outline', 'read_section', 'search', 'check_links', 'references', 'replace_section', 'insert_section')),"
                "'has_ast_facade': hasattr(s, 'ast') and all(hasattr(s.ast, m) for m in ("
                "'php', 'twig', 'yaml', 'config_outline')),"
                "'has_intel_facade': hasattr(s, 'intel') and all(hasattr(s.intel, m) for m in ("
                "'briefing', 'anomalies', 'domains', 'trace', 'simulate', 'evolution', 'invariants', "
                "'overlay', 'drift', 'calibrate', 'rename_route', 'rename_template', 'rename_parameter')),"
                "'has_regex_search': hasattr(s.fs, 'search_for_pattern'),"
                "'has_regex_bulk_replace': hasattr(s.edit, 'replace_in_files'),"
                "})"
            ))
            assert identity_check == {
                "patched_base": False,
                "backend_key": "symple-mago",
                "composite_key": "symple-php",
                "has_symbol_diags": True,
                "has_replace_lines": True,
                "has_symfony_facade": True,
                "has_docs_facade": True,
                "has_ast_facade": True,
                "has_intel_facade": True,
                "has_regex_search": False,
                "has_regex_bulk_replace": False,
            }, identity_check
            native_graph = references(json.loads(await repl(graph_code())), owner, "__construct")
            assert interface.lower() in native_graph.get("signature", set()), native_graph
            assert concrete.lower() not in native_graph.get("body", set()), native_graph

        generation = prepare()
        binding = root / ".symple/mcp.json"
        before_binding = binding.read_bytes()
        verify_method()
        verify_method("RepairProbe/missing", lookup="missing")
        status, diagnostics = analyze(launcher, root, source)
        expected = diagnostics.get(source, set())
        assert status == 1 and any(code == "invalid-return-statement" for code, _ in expected), (status, diagnostics)
        async with asyncio.timeout(300), provider_session(launcher, root) as repl:
            enriched = references(json.loads(await repl(graph_code())), owner, "__construct")
            assert interface.lower() in enriched.get("signature", set()), enriched
            assert concrete.lower() in enriched.get("body", set()), enriched
            assert replacement.lower() not in enriched.get("body", set()), enriched

            # Stage 3: Graph-first parity across Serena REPL, CLI, and Mate (zero character counting).
            repl_service = json.loads(await repl(f"json.dumps(s.symfony.resolve_service({interface!r}))"))
            assert repl_service["found"] is True and repl_service["complete"] is True, repl_service
            assert repl_service["resolved_class"] == concrete, repl_service
            assert repl_service["alias_chain"] == [interface, concrete], repl_service
            assert any(c["service_id"] == owner for c in repl_service["consumers"]), repl_service

            cli_service_raw = subprocess.run(
                [php, "vendor/bin/symple", "resolve-service", interface, "--format=json"],
                cwd=root, text=True, capture_output=True, timeout=60,
            )
            assert cli_service_raw.returncode == 0, (cli_service_raw.returncode, cli_service_raw.stdout, cli_service_raw.stderr)
            cli_service = json.loads(cli_service_raw.stdout)["data"]
            for key in ("preparation_generation", "service_id", "resolved_class", "alias_chain", "consumers"):
                assert cli_service[key] == repl_service[key], (key, cli_service, repl_service)

            mate_service_raw = subprocess.run(
                [php, "vendor/bin/mate", "tools:call", "symple_resolve_service", f"--query={interface}", "--format=json"],
                cwd=root, text=True, capture_output=True, timeout=60,
            )
            assert mate_service_raw.returncode == 0, (mate_service_raw.returncode, mate_service_raw.stdout, mate_service_raw.stderr)
            mate_service = json.loads(mate_service_raw.stdout)["untrusted_data"]["data"]
            for key in ("preparation_generation", "service_id", "resolved_class", "alias_chain", "consumers"):
                assert mate_service[key] == repl_service[key], (key, mate_service, repl_service)

            # Graph impact traversal on concrete PHP symbol traces back through DI alias to Consumer.
            di_impact = json.loads(await repl(f"json.dumps(s.symfony.impact('symbol:' + {concrete!r}, depth=3))"))
            di_impact_ids = {n["id"] for n in di_impact["nodes"]}
            assert {f"symbol:{concrete}", f"service:{concrete}", f"service:{interface}", f"service:{owner}"} <= di_impact_ids, di_impact

            # Graph node + multi-hop neighbors + blast radius across routes, controllers, and Twig templates.
            repl_route = json.loads(await repl("json.dumps(s.symfony.node('route:development_home'))"))
            assert repl_route["found"] is True and repl_route["node"]["path"] == "/", repl_route
            cli_route_raw = subprocess.run(
                [php, "vendor/bin/symple", "graph", "node", "route:development_home", "--format=json"],
                cwd=root, text=True, capture_output=True, timeout=60,
            )
            assert cli_route_raw.returncode == 0, (cli_route_raw.returncode, cli_route_raw.stdout, cli_route_raw.stderr)
            cli_route = json.loads(cli_route_raw.stdout)["data"]
            mate_route_raw = subprocess.run(
                [php, "vendor/bin/mate", "tools:call", "symple_graph", "--action=node", "--query=route:development_home", "--format=json"],
                cwd=root, text=True, capture_output=True, timeout=60,
            )
            assert mate_route_raw.returncode == 0, (mate_route_raw.returncode, mate_route_raw.stdout, mate_route_raw.stderr)
            mate_route = json.loads(mate_route_raw.stdout)["untrusted_data"]["data"]
            for key in ("preparation_generation", "node", "outgoing", "incoming"):
                assert cli_route[key] == repl_route[key] == mate_route[key], (key, repl_route, cli_route, mate_route)

            route_neighbors = json.loads(await repl("json.dumps(s.symfony.neighbors('route:development_home', direction='out', depth=3))"))
            route_neighbor_ids = {n["id"] for n in route_neighbors["nodes"]}
            assert {
                "route:development_home",
                "symbol:App\\Controller\\DevelopmentController::index",
                "template:development.html.twig",
                "template:base.html.twig",
                "route:development_panel",
            } <= route_neighbor_ids, route_neighbors

            base_impact = json.loads(await repl("json.dumps(s.symfony.impact('template:base.html.twig', depth=3))"))
            base_impact_ids = {n["id"] for n in base_impact["nodes"]}
            assert {
                "template:base.html.twig",
                "template:development.html.twig",
                "template:panel.html.twig",
                "symbol:App\\Controller\\DevelopmentController::index",
                "route:development_home",
            } <= base_impact_ids, base_impact

            # Stage 4: Zero-regex live Docs AST + cross-layer doc impact + Structural PHP/Twig/YAML AST queries!
            sample_doc = root / "docs/ROUTES.md"
            sample_doc.parent.mkdir(parents=True, exist_ok=True)
            sample_doc.write_text(
                "# Routes Guide\n\n## Home Entry\n\nRoute `route:development_home` renders `template:development.html.twig`.\n\nSee [Agents](../AGENTS.md).\n",
                encoding="utf-8",
            )
            try:
                docs_listed = json.loads(await repl("json.dumps(s.docs.list())"))
                assert any(d["path"] == "docs/ROUTES.md" for d in docs_listed["documents"]), docs_listed
                docs_search = json.loads(await repl("json.dumps(s.docs.search('route:development_home'))"))
                assert docs_search["matches"][0]["path"] == "docs/ROUTES.md" and docs_search["matches"][0]["match_kind"] == "code_span_exact", docs_search
                docs_links = json.loads(await repl("json.dumps(s.docs.check_links('docs/ROUTES.md', broken_only=True))"))
                assert docs_links["broken_count"] == 0, docs_links
                # Cross-layer impact on base.html.twig reaches docs/ROUTES.md live WITHOUT re-running prepare!
                impact_with_docs = json.loads(await repl("json.dumps(s.symfony.impact('template:base.html.twig', depth=3))"))
                assert any(r["file"] == "docs/ROUTES.md" and r["slug"] == "home-entry" for r in impact_with_docs["doc_references"]), impact_with_docs
                # AST section edit via s.docs.replace_section leaves PHP preparation completely fresh!
                await repl("s.docs.replace_section('docs/ROUTES.md', 'home-entry', 'Updated: `route:development_home` is live.')")
                assert "Updated: `route:development_home` is live." in sample_doc.read_text(encoding="utf-8")
                still_fresh_node = json.loads(await repl("json.dumps(s.symfony.node('route:development_home'))"))
                assert still_fresh_node["found"] is True and still_fresh_node["preparation_generation"] == repl_route["preparation_generation"], still_fresh_node

                # Structural AST queries across PHP, Twig, and YAML via Serena REPL + CLI + Mate!
                repl_php_ast = json.loads(await repl("json.dumps(s.ast.php(kind='method', attribute='Route'))"))
                assert any(m["name"] == "App\\Controller\\DevelopmentController::index" for m in repl_php_ast["matches"]), repl_php_ast
                cli_php_ast_raw = subprocess.run(
                    [php, "vendor/bin/symple", "ast", "php", "--kind=method", "--attribute=Route", "--format=json"],
                    cwd=root, text=True, capture_output=True, timeout=60,
                )
                assert cli_php_ast_raw.returncode == 0, (cli_php_ast_raw.returncode, cli_php_ast_raw.stdout, cli_php_ast_raw.stderr)
                assert json.loads(cli_php_ast_raw.stdout)["data"]["matches"] == repl_php_ast["matches"]

                repl_twig_ast = json.loads(await repl("json.dumps(s.ast.twig(kind='extends'))"))
                assert any(m["name"] == "base.html.twig" for m in repl_twig_ast["matches"]), repl_twig_ast

                repl_yaml_ast = json.loads(await repl("json.dumps(s.ast.yaml(key_path='services.*'))"))
                assert repl_yaml_ast["total"] >= 1, repl_yaml_ast

                # Stage 5: Whole-Application Intelligence (`s.intel`), evolution ledger, pre-flight simulation,
                # proactive anomaly detection, and AST-verified transactional cross-layer refactoring preview!
                repl_briefing = json.loads(await repl("json.dumps(s.intel.briefing())"))
                assert repl_briefing["complete"] is True and repl_briefing["ecosystem"]["symfony_version"], repl_briefing
                assert repl_briefing["evolution"]["total_snapshots"] >= 1, repl_briefing

                cli_briefing_raw = subprocess.run(
                    [php, "vendor/bin/symple", "intel", "briefing", "--format=json"],
                    cwd=root, text=True, capture_output=True, timeout=60,
                )
                assert cli_briefing_raw.returncode == 0, (cli_briefing_raw.returncode, cli_briefing_raw.stdout, cli_briefing_raw.stderr)
                cli_briefing = json.loads(cli_briefing_raw.stdout)["data"]

                mate_briefing_raw = subprocess.run(
                    [php, "vendor/bin/mate", "tools:call", "symple_intel", "--action=briefing", "--format=json"],
                    cwd=root, text=True, capture_output=True, timeout=60,
                )
                assert mate_briefing_raw.returncode == 0, (mate_briefing_raw.returncode, mate_briefing_raw.stdout, mate_briefing_raw.stderr)
                mate_briefing = json.loads(mate_briefing_raw.stdout)["untrusted_data"]["data"]
                for key in ("preparation_generation", "ecosystem", "topology", "domains", "keystones"):
                    assert repl_briefing[key] == cli_briefing[key] == mate_briefing[key], (key, repl_briefing, cli_briefing, mate_briefing)

                repl_trace = json.loads(await repl("json.dumps(s.intel.trace('route:development_home'))"))
                assert repl_trace["found"] is True and "template" in repl_trace["layers"], repl_trace
                assert any(r["file"] == "docs/ROUTES.md" for r in repl_trace["doc_references"]), repl_trace

                repl_sim = json.loads(await repl("json.dumps(s.intel.simulate('templates/base.html.twig'))"))
                assert "template:base.html.twig" in repl_sim["seed_nodes"] and repl_sim["impacted_count"] >= 3, repl_sim
                assert any(r["file"] == "docs/ROUTES.md" for r in repl_sim["affected_docs"]), repl_sim

                repl_refactor = json.loads(await repl("json.dumps(s.intel.rename_route('development_home', 'development_landing', apply=False))"))
                assert repl_refactor["applied"] is False and repl_refactor["preview"] is True and repl_refactor["verified_syntax"] is True, repl_refactor
                assert repl_refactor["edits_by_layer"]["php"] >= 1 and repl_refactor["edits_by_layer"]["markdown"] >= 1, repl_refactor

                # Stage 6: Multi-plane unsaved buffer overlay, cross-plane drift, and observer calibration live in Docker Serena!
                ctrl_rel = "src/Controller/DevelopmentController.php"
                ctrl_disk = (root / ctrl_rel).read_text(encoding="utf-8")
                ctrl_sha_before = hashlib.sha256(ctrl_disk.encode("utf-8")).hexdigest()
                ctrl_buf = ctrl_disk.replace("development_home", "development_landing")
                repl_overlay = json.loads(await repl(f"json.dumps(s.intel.overlay(buffers={{{ctrl_rel!r}: {ctrl_buf!r}}}))"))
                assert repl_overlay["action"] == "overlay" and "buffer" in repl_overlay["planes"] and "disk" in repl_overlay["planes"], repl_overlay
                assert any(f["category"] == "plane_drift" for f in repl_overlay["findings"]), repl_overlay
                repl_drift = json.loads(await repl(f"json.dumps(s.intel.drift(buffers={{{ctrl_rel!r}: {ctrl_buf!r}}}))"))
                assert repl_drift["action"] == "drift" and repl_drift["findings_count"] >= 1, repl_drift
                repl_cal = json.loads(await repl("json.dumps(s.intel.calibrate())"))
                assert repl_cal["action"] == "calibrate" and len(repl_cal["results"]) >= 5, repl_cal
                assert hashlib.sha256((root / ctrl_rel).read_bytes()).hexdigest() == ctrl_sha_before, "Overlay mutated disk!"
            finally:
                if sample_doc.exists():
                    sample_doc.unlink()
                try:
                    sample_doc.parent.rmdir()
                except OSError:
                    pass
            observed = json.loads(await repl(f"s.lsp.find_symbol('RepairProbe', relative_path={source!r}, include_body=True)"))
            assert any("keep-project-value" in symbol.get("body", "") for symbol in observed), observed
            diagnostic_result = json.loads(await repl(f"s.lsp.get_diagnostics_for_file({source!r})"))
            before_codes = {(issue["code"], issue["range"]["start"]["line"])
                            for groups in diagnostic_result.get(source, {}).values() for group in groups.values()
                            for issue in group if issue["source"] == "mago"}
            assert expected <= before_codes, (expected, before_codes)
            symbol_diags = json.loads(await repl(f"s.lsp.get_diagnostics_for_symbol('RepairProbe/total', reference_file={source!r})"))
            assert any(issue["code"] == "invalid-return-statement"
                       for groups in symbol_diags.get(source, {}).values() for group in groups.values()
                       for issue in group if issue["source"] == "mago"), symbol_diags
            await repl("symple_acceptance_state = 41")
            await repl(f"s.edit.replace_content({source!r}, \"return 'wrong';\", 'return 4;', 'literal')")
            assert "return 4;" in (root / source).read_text(), "Serena did not perform the requested repair"
            assert "keep-project-value" in (root / source).read_text(), "The repair replaced unrelated customization"
            configuration.write_text(configuration.read_text().replace(concrete, replacement))
            stale = await repl(graph_code(), allow_error=True)
            assert re.search(r"stale|prepare|preparation", stale, re.I), stale
            stale_service = await repl(f"s.symfony.resolve_service({interface!r})", allow_error=True)
            assert re.search(r"stale|prepare|preparation", stale_service, re.I), stale_service
            cli_stale = subprocess.run(
                [php, "vendor/bin/symple", "resolve-service", interface, "--format=json"],
                cwd=root, text=True, capture_output=True, timeout=60,
            )
            assert cli_stale.returncode == 2 and json.loads(cli_stale.stdout)["status"] == "incomplete", (cli_stale.returncode, cli_stale.stdout)
            await asyncio.to_thread(verify_method, wiring="stale_or_unavailable", lookup="not_run")
            # Recompile independently while the same Serena session remains alive.
            # The next graph query must restart its old worker and observe the new binding.
            renewed = await asyncio.to_thread(prepare)
            assert renewed != generation, "Changed source and binding reused a preparation identity"
            refreshed = references(json.loads(await repl(graph_code())), owner, "__construct")
            assert replacement.lower() in refreshed.get("body", set()), refreshed
            assert concrete.lower() not in refreshed.get("body", set()), refreshed
            refreshed_service = json.loads(await repl(f"json.dumps(s.symfony.resolve_service({interface!r}))"))
            assert refreshed_service["resolved_class"] == replacement and refreshed_service["alias_chain"] == [interface, replacement], refreshed_service

            # Stage 2 Decision Test #2: Mago + Symfony composition, non-BMP offset, Twig, parity, and fail-closed checks.
            (root / composite_controller).parent.mkdir(parents=True, exist_ok=True)
            (root / composite_twig).parent.mkdir(parents=True, exist_ok=True)
            (root / composite_controller).write_text(composite_controller_source, encoding="utf-8")
            (root / composite_twig).write_text(composite_twig_source, encoding="utf-8")
            await asyncio.to_thread(prepare)
            await repl("s.lsp.restart_language_server()")

            # Stage 5 live anomaly detection catches the broken route reference across PHP & Twig without being asked!
            broken_anomalies = json.loads(await repl("json.dumps(s.intel.anomalies(category='broken_reference'))"))
            assert any("app_symple_missing_route" in str(a.get("target", "")) for a in broken_anomalies["anomalies"]), broken_anomalies

            combined_grouped = json.loads(await repl(f"s.lsp.get_diagnostics_for_file({composite_controller!r})"))
            combined_issues = flatten_diagnostics(combined_grouped, composite_controller)
            mago_issues = [i for i in combined_issues if i.get("source") == "mago"]
            sf_issues = [i for i in combined_issues if i.get("source") == "symfony"]
            assert any(i.get("code") == "invalid-return-statement" for i in mago_issues), combined_issues
            assert any(i.get("code") == "route.not_found" for i in sf_issues), combined_issues

            # Non-BMP offset proof: slice exact route string after '🚀' using returned code-point coordinates.
            route_issue = next(i for i in sf_issues if i.get("code") == "route.not_found")
            ctrl_lines = (root / composite_controller).read_text(encoding="utf-8").splitlines()
            start_pos, end_pos = route_issue["range"]["start"], route_issue["range"]["end"]
            assert start_pos["line"] == end_pos["line"], route_issue
            assert ctrl_lines[start_pos["line"]][start_pos["character"]:end_pos["character"]] == "app_symple_missing_route", (
                route_issue, ctrl_lines[start_pos["line"]]
            )

            # Parity check against `symfony-lsp check --format=json` on the exact same saved files.
            checker_raw = json.loads(await repl(
                "json.dumps((lambda p: {'code': p.returncode, 'body': json.loads(p.stdout)})("
                f"__import__('subprocess').run(['symfony-lsp', 'check', '--format=json', '--workspace=/app', "
                f"'/app/' + {composite_controller!r}, '/app/' + {composite_twig!r}], capture_output=True, text=True, timeout=120)))"
            ))
            assert checker_raw["code"] == 10 and checker_raw["body"]["complete"] is True, checker_raw
            checker_ctrl = next(d for d in checker_raw["body"]["diagnostics"] if d["workspacePath"] == composite_controller)
            assert checker_ctrl["code"] == route_issue["code"] and checker_ctrl["range"]["start"]["line"] == start_pos["line"]
            # Checker reports UTF-16 (+1 after '🚀'); composite adapter translates to code points.
            assert checker_ctrl["range"]["start"]["character"] == start_pos["character"] + 1, (checker_ctrl, route_issue)

            # Rich s.symfony report preserves completeness and provenance.
            sf_report = json.loads(await repl(f"json.dumps(s.symfony.get_file_diagnostics({composite_controller!r}))"))
            assert sf_report["complete"] is True, sf_report
            assert any(d["source"] == "mago" and d["code"] == "invalid-return-statement" for d in sf_report["diagnostics"]), sf_report
            assert any(d["source"] == "symfony" and d["code"] == "route.not_found" and d.get("provenance", {}).get("feature") == "route"
                       for d in sf_report["diagnostics"]), sf_report

            # Fix ONLY the misspelled route and observe ONLY the Symfony finding disappear while Mago's stays.
            await repl(f"s.edit.replace_content({composite_controller!r}, 'app_symple_missing_route', 'app_symple_composite_probe', 'literal')")
            after_route_fix = flatten_diagnostics(
                json.loads(await repl(f"s.lsp.get_diagnostics_for_file({composite_controller!r})")),
                composite_controller,
            )
            assert any(i.get("source") == "mago" and i.get("code") == "invalid-return-statement" for i in after_route_fix), after_route_fix
            assert not any(i.get("source") == "symfony" and i.get("code") == "route.not_found" for i in after_route_fix), after_route_fix

            # Twig proof: misspelled route in Twig is reported under <file> with exact range matching checker.
            twig_grouped = json.loads(await repl(f"s.lsp.get_diagnostics_for_file({composite_twig!r})"))
            twig_issues = flatten_diagnostics(twig_grouped, composite_twig)
            twig_route = next((i for i in twig_issues if i.get("source") == "symfony" and i.get("code") == "route.not_found"), None)
            assert twig_route is not None, twig_grouped
            twig_line = (root / composite_twig).read_text(encoding="utf-8").splitlines()[twig_route["range"]["start"]["line"]]
            assert twig_line[twig_route["range"]["start"]["character"]:twig_route["range"]["end"]["character"]] == "app_symple_missing_route", (
                twig_route, twig_line
            )

            # Stage 3: YAML diagnostics, diagnose_project, and cross-layer PHP <-> Twig resolve/references/hover.
            (root / yaml_probe).write_text(
                "services:\n"
                "    app.symple_yaml_probe:\n"
                "        class: App\\Controller\\DevelopmentController\n"
                "        arguments:\n"
                "            - '%app.symple_missing_yaml_param%'\n",
                encoding="utf-8",
            )
            yaml_grouped = json.loads(await repl(f"s.lsp.get_diagnostics_for_file({yaml_probe!r})"))
            yaml_issues = flatten_diagnostics(yaml_grouped, yaml_probe)
            assert any(i.get("source") == "symfony" and i.get("code") == "parameter.not_found" for i in yaml_issues), yaml_grouped

            project_report = json.loads(await repl(
                f"json.dumps(s.symfony.diagnose_project([{composite_twig!r}, {yaml_probe!r}]))"
            ))
            assert project_report["complete"] is True, project_report
            proj_codes = {(d["path"], d["code"]) for d in project_report["diagnostics"]}
            assert (composite_twig, "route.not_found") in proj_codes, project_report
            assert (yaml_probe, "parameter.not_found") in proj_codes, project_report
            (root / yaml_probe).unlink(missing_ok=True)

            # Fix the Twig route to the valid controller route, prove template edits invalidate the graph,
            # then re-prepare and prove graph-first cross-layer impact (PHP + Twig) with zero character counting.
            await repl(f"s.edit.replace_content({composite_twig!r}, 'app_symple_missing_route', 'app_symple_composite_probe', 'literal')")
            stale_graph = await repl("s.symfony.graph_summary()", allow_error=True)
            assert re.search(r"stale|prepare|preparation", stale_graph, re.I), stale_graph
            await asyncio.to_thread(prepare)

            probe_impact = json.loads(await repl("json.dumps(s.symfony.impact('route:app_symple_composite_probe', depth=2))"))
            probe_impact_ids = {n["id"] for n in probe_impact["nodes"]}
            assert {
                "route:app_symple_composite_probe",
                "symbol:App\\Controller\\SympleCompositeProbeController::probe",
                "template:symple_composite_probe.html.twig",
            } <= probe_impact_ids, probe_impact

            cli_sf_check = subprocess.run(
                [launcher, "--trust-project-code", "symfony-check", "--format=json", composite_controller, composite_twig],
                cwd=root, text=True, capture_output=True, timeout=120,
            )
            assert cli_sf_check.returncode == 0, (cli_sf_check.returncode, cli_sf_check.stdout, cli_sf_check.stderr)
            cli_sf_payload = json.loads(cli_sf_check.stdout)
            assert cli_sf_payload["complete"] is True and cli_sf_payload["diagnostics"] == [], cli_sf_payload

            # Unavailable Symfony provider proof: fails closed on stock API and reports complete=False on s.symfony.
            unavailable_check = json.loads(await repl(
                "import os\n"
                "os.environ['SYMFONY_LSP_BINARY'] = '/nonexistent/symfony-lsp'\n"
                "try:\n"
                "    stock_err = None\n"
                "    try:\n"
                f"        s.lsp.get_diagnostics_for_file({composite_controller!r})\n"
                "    except Exception as exc:\n"
                "        stock_err = str(exc)\n"
                f"    rich_rep = s.symfony.get_file_diagnostics({composite_controller!r})\n"
                "finally:\n"
                "    os.environ.pop('SYMFONY_LSP_BINARY', None)\n"
                "json.dumps({'stock_err': stock_err, 'complete': rich_rep['complete'], "
                "'sf_state': {p['provider']: p['state'] for p in rich_rep['providers']}['symfony']})"
            ))
            assert unavailable_check["stock_err"] and "unavailable" in unavailable_check["stock_err"].lower(), unavailable_check
            assert unavailable_check["complete"] is False and unavailable_check["sf_state"] == "unavailable", unavailable_check

            # Clean up Stage 2 probes before running final clean-state verify_method().
            (root / composite_controller).unlink(missing_ok=True)
            (root / composite_twig).unlink(missing_ok=True)
            await asyncio.to_thread(prepare)

            # Confirm the evolution ledger recorded multiple structural snapshots & deltas automatically across preparations.
            repl_evolution = json.loads(await repl("json.dumps(s.intel.evolution())"))
            assert repl_evolution["total_snapshots"] >= 2 and repl_evolution["latest_delta"] is not None, repl_evolution

        verify_method()
        assert binding.read_bytes() == before_binding, "Verification changed the saved binding"
        status, fixed = analyze(launcher, root, source)
        assert status == 0 and not fixed.get(source), (status, fixed)
        runtime = subprocess.check_output([php, "-r",
            r"require 'vendor/autoload.php'; echo json_encode([(new \App\SympleProviderAcceptance\RepairProbe())->total(), \App\SympleProviderAcceptance\RepairProbe::CUSTOMIZATION]);"],
            cwd=root, text=True, timeout=30)
        assert json.loads(runtime) == [4, "keep-project-value"], runtime
        async with asyncio.timeout(240), provider_session(launcher, root) as repl:
            assert (await repl("'symple_acceptance_state' in globals()")).strip() == "False"
            result = json.loads(await repl(f"s.lsp.find_symbol('total', relative_path={source!r}, include_body=True)"))
            assert any("return 4;" in symbol.get("body", "") for symbol in result), result
        assert settings.read_text() == "project_name: application-owned\nlanguage_servers: [php]\n"
        print("Installed archive: unpatched Serena backend, composite Mago+Symfony diagnostics, non-BMP offsets, Twig, fail-closed completeness, graph refresh, direct repair, reconnect and real PHP execution passed.")
    finally:
        shutil.rmtree(directory, ignore_errors=True)
        configuration.unlink(missing_ok=True)
        (root / composite_controller).unlink(missing_ok=True)
        (root / composite_twig).unlink(missing_ok=True)
        (root / yaml_probe).unlink(missing_ok=True)
        shutil.rmtree(root / "var/symfony-lsp", ignore_errors=True)
        (root / ".symple/mago/config.toml").write_bytes(saved_config)
        if previous_settings is None:
            settings.unlink(missing_ok=True)
        else:
            settings.write_bytes(previous_settings)
        # The owned probes were removed; the consumer should leave with truthful fresh state.
        prepare()


async def check_archive_consumer(launcher: Path, root: Path):
    await check_consumer(launcher)
    await check_installed(launcher, root)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--application", type=Path, help="Prepared disposable archive consumer")
    parser.add_argument("--launcher", type=Path, help="Installed consumer launcher; requires --application")
    arguments = parser.parse_args()
    if arguments.launcher and not arguments.application:
        parser.error("--launcher requires --application")
    launcher = (arguments.launcher or arguments.application / "vendor/bin/symple-mago") if arguments.application else LAUNCHER
    launcher = launcher.resolve()
    for provider in ("cli", "serena"):
        version = subprocess.check_output([launcher, "version", provider], text=True, timeout=30).strip()
        assert version == "mago 1.61.0", (provider, version)
    if arguments.application:
        asyncio.run(check_archive_consumer(launcher, arguments.application.resolve()))
    else:
        asyncio.run(check_consumer())
