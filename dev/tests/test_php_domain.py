"""Host-independent unit tests for `symple-php-domain` (must run with zero Serena imports)."""
from __future__ import annotations

from contextlib import contextmanager
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

DOMAIN_SRC = Path(__file__).resolve().parents[2] / "resources/mago/serena/domain/src"
if str(DOMAIN_SRC) not in sys.path:
    sys.path.insert(0, str(DOMAIN_SRC))

from symple_php_domain.config_ast import config_outline, query_yaml_ast
from symple_php_domain.container import allow_regex_search, resolve_service_binding
from symple_php_domain.diagnostics import (
    compose_file_diagnostics,
    is_symfony_config_path,
    is_symfony_supported_path,
)
from symple_php_domain.docs import (
    check_doc_links,
    doc_outline,
    doc_references,
    insert_doc_section,
    list_docs,
    read_doc_section,
    replace_doc_section,
    search_docs,
)
from symple_php_domain.graph import (
    VALID_KINDS,
    graph_summary,
    resolve_graph_node,
    search_graph_nodes,
    traverse_graph,
)
from symple_php_domain.intelligence import (
    intel_anomalies,
    intel_briefing,
    intel_evolution,
    intel_simulate,
    intel_trace,
    refactor_cross_layer,
)
from symple_php_domain.models import OPERATION_CONTRACTS, Diagnostic, DiagnosticsObservation, IncompleteAnalysisError, Position, Range
from symple_php_domain.positions import codepoint_to_utf16, convert_range_utf16_to_codepoint, utf16_to_codepoint
from symple_php_domain.symfony import SymfonyDiagnosticsProvider, is_symfony_workspace


def symfony_json_payload(*, diagnostics=None, complete=True, project_complete=True, mode="runtime", errors=None, encoding="utf-16"):
    return json.dumps({
        "schemaVersion": 1,
        "tool": {"name": "Symfony Language Tools", "version": "0.24.2"},
        "complete": complete,
        "coordinates": {
            "lineBase": 0,
            "characterBase": 0,
            "characterEncoding": encoding,
            "endExclusive": True,
        },
        "projects": [
            {
                "id": ".",
                "environment": "dev",
                "analysis": {"mode": mode, "reason": None},
                "source": {"state": "ready"},
                "runtime": {"state": "ready" if project_complete else "failed"},
                "complete": project_complete,
            }
        ],
        "diagnostics": diagnostics or [],
        "baseline": {"path": None, "mode": "none", "strict": False, "stale": []},
        "summary": {"diagnostics": len(diagnostics or []), "active": len(diagnostics or []), "matched": 0, "stale": 0, "blocking": len(diagnostics or [])},
        "errors": errors or [],
    })


class PhpDomainTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name).resolve()

    def make_symfony_workspace(self):
        (self.root / "composer.json").write_text(json.dumps({
            "require": {"symfony/framework-bundle": "8.3.*@dev"},
        }))
        (self.root / "src/Controller").mkdir(parents=True, exist_ok=True)
        (self.root / "templates").mkdir(parents=True, exist_ok=True)

    @contextmanager
    def assertRaisesMessage(self, exc_type, expected_substring: str):
        with self.assertRaises(exc_type) as ctx:
            yield
        self.assertIn(expected_substring, str(ctx.exception))

    def test_domain_imports_without_serena_or_solidlsp(self):
        for forbidden in ("serena", "solidlsp"):
            self.assertNotIn(forbidden, sys.modules)
        self.assertTrue(OPERATION_CONTRACTS)

    def test_utf16_position_conversion_handles_non_bmp_characters_and_rejects_split_surrogates(self):
        text = "<?php\n$url = '🚀' . $this->generateUrl('app_missing_route');\n"
        # '🚀' is 1 Python code point (index 8) and 2 UTF-16 code units (8..10)
        self.assertEqual(8, utf16_to_codepoint(text, 1, 8))
        with self.assertRaises(ValueError):
            utf16_to_codepoint(text, 1, 9)
        self.assertEqual(9, utf16_to_codepoint(text, 1, 10))
        start_cp = text.splitlines()[1].index("app_missing_route")
        end_cp = start_cp + len("app_missing_route")
        start_u16 = codepoint_to_utf16(text, 1, start_cp)
        end_u16 = codepoint_to_utf16(text, 1, end_cp)
        self.assertEqual(start_cp + 1, start_u16)
        self.assertEqual(end_cp + 1, end_u16)
        converted = convert_range_utf16_to_codepoint(text, 1, start_u16, 1, end_u16)
        self.assertEqual("app_missing_route", text.splitlines()[1][converted.start.character:converted.end.character])

    def test_non_symfony_workspace_reports_not_applicable_and_returns_mago_findings(self):
        (self.root / "composer.json").write_text("{}\n")
        (self.root / "src").mkdir()
        (self.root / "src/Broken.php").write_text('<?php\nfunction broken(): int { return "wrong"; }\n')
        self.assertFalse(is_symfony_workspace(self.root))
        mago_diag = Diagnostic(
            path="src/Broken.php",
            range=Range(Position(1, 32), Position(1, 39)),
            severity=1,
            code="invalid-return-statement",
            source="mago",
            message="Invalid return type",
        )
        report = compose_file_diagnostics(
            self.root,
            "src/Broken.php",
            mago_supplier=lambda _: DiagnosticsObservation(diagnostics=(mago_diag,)),
            symfony_provider=SymfonyDiagnosticsProvider(binary="/nonexistent/symfony-lsp"),
            trust_project_code=True,
            require_complete=True,
        )
        self.assertTrue(report.complete)
        self.assertEqual((mago_diag,), report.diagnostics)
        by_provider = {p.provider: p for p in report.providers}
        self.assertEqual("ready", by_provider["mago"].state)
        self.assertEqual("not_applicable", by_provider["symfony"].state)

    def test_symfony_workspace_combines_mago_and_symfony_findings_with_non_bmp_offsets(self):
        self.make_symfony_workspace()
        controller = self.root / "src/Controller/ProbeController.php"
        line = "        $url = '🚀' . $this->generateUrl('app_missing_route');"
        controller.write_text("<?php\n" + line + "\nreturn $url;\n", encoding="utf-8")
        start_cp = line.index("app_missing_route")
        end_cp = start_cp + len("app_missing_route")
        start_u16 = codepoint_to_utf16(controller.read_text(encoding="utf-8"), 1, start_cp)
        end_u16 = codepoint_to_utf16(controller.read_text(encoding="utf-8"), 1, end_cp)

        mago_diag = Diagnostic(
            path="src/Controller/ProbeController.php",
            range=Range(Position(2, 7), Position(2, 11)),
            severity=1,
            code="invalid-return-statement",
            source="mago",
            message="Expected Response, got string",
        )
        sf_diag = {
            "project": ".",
            "path": "src/Controller/ProbeController.php",
            "workspacePath": "src/Controller/ProbeController.php",
            "range": {"start": {"line": 1, "character": start_u16}, "end": {"line": 1, "character": end_u16}},
            "severity": "error",
            "code": "route.not_found",
            "source": "symfony",
            "message": 'Route "app_missing_route" does not exist.',
            "baseline": "active",
            "provenance": {"feature": "route", "provider": "route", "environment": "dev", "analysisMode": "runtime"},
        }
        provider = SymfonyDiagnosticsProvider(binary="/fake/symfony-lsp")
        with patch.object(provider, "_resolve_binary", return_value="/fake/symfony-lsp"), \
             patch("symple_php_domain.symfony.subprocess.run", return_value=subprocess.CompletedProcess(
                 [], 10, symfony_json_payload(diagnostics=[sf_diag]), ""
             )):
            report = compose_file_diagnostics(
                self.root,
                "src/Controller/ProbeController.php",
                mago_supplier=lambda _: DiagnosticsObservation(diagnostics=(mago_diag,)),
                symfony_provider=provider,
                trust_project_code=True,
                require_complete=True,
            )

        self.assertTrue(report.complete)
        self.assertEqual(2, len(report.diagnostics))
        by_source = {d.source: d for d in report.diagnostics}
        self.assertEqual("invalid-return-statement", by_source["mago"].code)
        self.assertEqual("route.not_found", by_source["symfony"].code)
        self.assertEqual(start_cp, by_source["symfony"].range.start.character)
        self.assertEqual(end_cp, by_source["symfony"].range.end.character)
        self.assertEqual("app_missing_route", line[by_source["symfony"].range.start.character:by_source["symfony"].range.end.character])
        self.assertEqual("route", by_source["symfony"].provenance["feature"])

    def test_twig_diagnostics_do_not_require_mago_and_preserve_symfony_findings(self):
        self.make_symfony_workspace()
        twig = self.root / "templates/probe.html.twig"
        twig.write_text("<a href=\"{{ path('app_missing_route') }}\">🚀</a>\n", encoding="utf-8")
        sf_diag = {
            "project": ".",
            "path": "templates/probe.html.twig",
            "workspacePath": "templates/probe.html.twig",
            "range": {"start": {"line": 0, "character": 18}, "end": {"line": 0, "character": 35}},
            "severity": "error",
            "code": "route.not_found",
            "source": "symfony",
            "message": 'Route "app_missing_route" does not exist.',
            "provenance": {"feature": "route", "provider": "route", "environment": "dev", "analysisMode": "runtime"},
        }
        provider = SymfonyDiagnosticsProvider(binary="/fake/symfony-lsp")
        with patch.object(provider, "_resolve_binary", return_value="/fake/symfony-lsp"), \
             patch("symple_php_domain.symfony.subprocess.run", return_value=subprocess.CompletedProcess(
                 [], 10, symfony_json_payload(diagnostics=[sf_diag]), ""
             )):
            report = compose_file_diagnostics(
                self.root,
                "templates/probe.html.twig",
                mago_supplier=lambda _: (_ for _ in ()).throw(AssertionError("Mago must not be called for Twig")),
                symfony_provider=provider,
                trust_project_code=True,
                require_complete=True,
            )
        self.assertTrue(report.complete)
        self.assertEqual(1, len(report.diagnostics))
        self.assertEqual("route.not_found", report.diagnostics[0].code)
        by_provider = {p.provider: p for p in report.providers}
        self.assertEqual("not_applicable", by_provider["mago"].state)
        self.assertEqual("ready", by_provider["symfony"].state)

    def test_dot_prefixed_diagnostic_paths_preserve_leading_dots(self):
        self.make_symfony_workspace()
        hidden_dir = self.root / ".custom"
        hidden_dir.mkdir(parents=True, exist_ok=True)
        twig = hidden_dir / "probe.html.twig"
        twig.write_text("<a href=\"{{ path('app_missing_route') }}\">probe</a>\n", encoding="utf-8")
        provider = SymfonyDiagnosticsProvider(binary="/fake/symfony-lsp")
        for reported_path in (".custom/probe.html.twig", "./.custom/probe.html.twig", "././.custom/probe.html.twig"):
            sf_diag = {
                "project": ".",
                "path": reported_path,
                "workspacePath": reported_path,
                "range": {"start": {"line": 0, "character": 18}, "end": {"line": 0, "character": 35}},
                "severity": "error",
                "code": "route.not_found",
                "source": "symfony",
                "message": 'Route "app_missing_route" does not exist.',
            }
            with self.subTest(reported_path=reported_path), \
                 patch.object(provider, "_resolve_binary", return_value="/fake/symfony-lsp"), \
                 patch("symple_php_domain.symfony.subprocess.run", return_value=subprocess.CompletedProcess(
                     [], 10, symfony_json_payload(diagnostics=[sf_diag]), ""
                 )):
                report = compose_file_diagnostics(
                    self.root,
                    ".custom/probe.html.twig",
                    mago_supplier=None,
                    symfony_provider=provider,
                    trust_project_code=True,
                    require_complete=True,
                )
            self.assertTrue(report.complete)
            self.assertEqual(1, len(report.diagnostics))
            self.assertEqual(".custom/probe.html.twig", report.diagnostics[0].path)
            self.assertEqual("route.not_found", report.diagnostics[0].code)

    def test_unavailable_symfony_provider_fails_closed_in_symfony_workspace(self):
        self.make_symfony_workspace()
        (self.root / "src/Controller/ProbeController.php").write_text("<?php\n")
        provider = SymfonyDiagnosticsProvider(binary="/nonexistent/symfony-lsp")
        with self.assertRaisesMessage(IncompleteAnalysisError, "unavailable"):
            compose_file_diagnostics(
                self.root,
                "src/Controller/ProbeController.php",
                mago_supplier=lambda _: DiagnosticsObservation(),
                symfony_provider=provider,
                trust_project_code=True,
                require_complete=True,
            )
        report = compose_file_diagnostics(
            self.root,
            "src/Controller/ProbeController.php",
            mago_supplier=lambda _: DiagnosticsObservation(),
            symfony_provider=provider,
            trust_project_code=True,
            require_complete=False,
        )
        self.assertFalse(report.complete)
        self.assertEqual("unavailable", {p.provider: p for p in report.providers}["symfony"].state)

    def test_incomplete_exit_12_and_source_only_never_appear_clean(self):
        self.make_symfony_workspace()
        (self.root / "src/Controller/ProbeController.php").write_text("<?php\n")
        provider = SymfonyDiagnosticsProvider(binary="/fake/symfony-lsp")
        sf_diag = {
            "project": ".",
            "path": "src/Controller/ProbeController.php",
            "workspacePath": "src/Controller/ProbeController.php",
            "range": {"start": {"line": 0, "character": 0}, "end": {"line": 0, "character": 5}},
            "severity": "warning",
            "code": "env.syntax",
            "source": "symfony",
            "message": "Partial finding",
        }
        with patch.object(provider, "_resolve_binary", return_value="/fake/symfony-lsp"), \
             patch("symple_php_domain.symfony.subprocess.run", return_value=subprocess.CompletedProcess(
                 [], 12, symfony_json_payload(diagnostics=[sf_diag], complete=False, project_complete=False,
                                              errors=[{"category": "operational", "message": "Kernel failed to boot."}]), ""
             )):
            with self.assertRaisesMessage(IncompleteAnalysisError, "Kernel failed to boot"):
                compose_file_diagnostics(
                    self.root,
                    "src/Controller/ProbeController.php",
                    mago_supplier=lambda _: DiagnosticsObservation(),
                    symfony_provider=provider,
                    trust_project_code=True,
                    require_complete=True,
                )
            partial = compose_file_diagnostics(
                self.root,
                "src/Controller/ProbeController.php",
                mago_supplier=lambda _: DiagnosticsObservation(),
                symfony_provider=provider,
                trust_project_code=True,
                require_complete=False,
            )
            self.assertFalse(partial.complete)
            self.assertEqual(1, len(partial.diagnostics))

        with patch.object(provider, "_resolve_binary", return_value="/fake/symfony-lsp"), \
             patch("symple_php_domain.symfony.subprocess.run", return_value=subprocess.CompletedProcess(
                 [], 0, symfony_json_payload(mode="source-only"), ""
             )):
            with self.assertRaisesMessage(IncompleteAnalysisError, "Source-only"):
                compose_file_diagnostics(
                    self.root,
                    "src/Controller/ProbeController.php",
                    mago_supplier=lambda _: DiagnosticsObservation(),
                    symfony_provider=provider,
                    trust_project_code=True,
                    source_only=True,
                    require_complete=True,
                )
            labeled = compose_file_diagnostics(
                self.root,
                "src/Controller/ProbeController.php",
                mago_supplier=lambda _: DiagnosticsObservation(),
                symfony_provider=provider,
                trust_project_code=True,
                source_only=True,
                require_complete=False,
            )
            self.assertFalse(labeled.complete)
            self.assertEqual("source_only", {p.provider: p for p in labeled.providers}["symfony"].state)

    def test_mid_query_file_mutation_fails_closed(self):
        self.make_symfony_workspace()
        target = self.root / "src/Controller/ProbeController.php"
        target.write_text("<?php\n// rev 1\n")
        provider = SymfonyDiagnosticsProvider(binary="/fake/symfony-lsp")

        def mutating_run(*args, **kwargs):
            target.write_text("<?php\n// rev 2\n")
            return subprocess.CompletedProcess([], 0, symfony_json_payload(), "")

        with patch.object(provider, "_resolve_binary", return_value="/fake/symfony-lsp"), \
             patch("symple_php_domain.symfony.subprocess.run", side_effect=mutating_run):
            with self.assertRaisesMessage(IncompleteAnalysisError, "changed"):
                compose_file_diagnostics(
                    self.root,
                    "src/Controller/ProbeController.php",
                    mago_supplier=lambda _: DiagnosticsObservation(),
                    symfony_provider=provider,
                    trust_project_code=True,
                    require_complete=True,
                )

    def test_runtime_symfony_diagnostics_require_project_trust(self):
        self.make_symfony_workspace()
        (self.root / "src/Controller/ProbeController.php").write_text("<?php\n")
        provider = SymfonyDiagnosticsProvider(binary="/fake/symfony-lsp")
        with self.assertRaisesMessage(RuntimeError, "--trust-project-code"):
            compose_file_diagnostics(
                self.root,
                "src/Controller/ProbeController.php",
                mago_supplier=lambda _: DiagnosticsObservation(),
                symfony_provider=provider,
                trust_project_code=False,
                require_complete=True,
            )

    def test_project_diagnostics_combines_php_twig_yaml_and_rejects_escaping_targets(self):
        self.make_symfony_workspace()
        (self.root / "config/packages").mkdir(parents=True, exist_ok=True)
        ctrl = self.root / "src/Controller/ProbeController.php"
        ctrl_line = "        $url = '🚀' . $this->generateUrl('app_missing_route');"
        ctrl.write_text("<?php\n" + ctrl_line + "\n", encoding="utf-8")
        twig = self.root / "templates/probe.html.twig"
        twig.write_text("<a href=\"{{ path('app_missing_route') }}\">🚀</a>\n", encoding="utf-8")
        yaml_cfg = self.root / "config/packages/probe.yaml"
        yaml_cfg.write_text("services:\n    app.probe:\n        arguments: ['%missing_param%']\n", encoding="utf-8")
        dot_twig = self.root / ".custom/probe.html.twig"
        dot_twig.parent.mkdir(parents=True, exist_ok=True)
        dot_twig.write_text("<a href=\"{{ path('app_missing_route') }}\">dot</a>\n", encoding="utf-8")

        self.assertTrue(is_symfony_config_path("config/packages/probe.yaml"))
        self.assertTrue(is_symfony_config_path("config/services.xml"))
        self.assertTrue(is_symfony_supported_path("config/services.yml"))
        self.assertFalse(is_symfony_supported_path("README.md"))

        start_cp = ctrl_line.index("app_missing_route")
        end_cp = start_cp + len("app_missing_route")
        start_u16 = codepoint_to_utf16(ctrl.read_text(encoding="utf-8"), 1, start_cp)
        end_u16 = codepoint_to_utf16(ctrl.read_text(encoding="utf-8"), 1, end_cp)

        diags = [
            {
                "workspacePath": "src/Controller/ProbeController.php",
                "range": {"start": {"line": 1, "character": start_u16}, "end": {"line": 1, "character": end_u16}},
                "severity": "error",
                "code": "route.not_found",
                "source": "symfony",
                "message": "Missing route in PHP",
            },
            {
                "workspacePath": "templates/probe.html.twig",
                "range": {"start": {"line": 0, "character": 18}, "end": {"line": 0, "character": 35}},
                "severity": "error",
                "code": "route.not_found",
                "source": "symfony",
                "message": "Missing route in Twig",
            },
            {
                "workspacePath": "config/packages/probe.yaml",
                "range": {"start": {"line": 2, "character": 21}, "end": {"line": 2, "character": 36}},
                "severity": "error",
                "code": "parameter.not_found",
                "source": "symfony",
                "message": "Missing parameter in YAML",
            },
            {
                "workspacePath": "./.custom/probe.html.twig",
                "range": {"start": {"line": 0, "character": 18}, "end": {"line": 0, "character": 35}},
                "severity": "error",
                "code": "route.not_found",
                "source": "symfony",
                "message": "Missing route in dot-prefixed Twig",
            },
        ]
        provider = SymfonyDiagnosticsProvider(binary="/fake/symfony-lsp")
        for bad_target in ("../outside.php", "/etc/passwd", "src\\Controller\\ProbeController.php", "src/../etc/passwd"):
            with self.subTest(bad_target=bad_target), self.assertRaises(ValueError):
                provider.check_project(self.root, [bad_target], trust_project_code=True)

        with patch.object(provider, "_resolve_binary", return_value="/fake/symfony-lsp"), \
             patch("symple_php_domain.symfony.subprocess.run", return_value=subprocess.CompletedProcess(
                 [], 10, symfony_json_payload(diagnostics=diags), ""
             )):
            report = provider.check_project(
                self.root,
                ["src/Controller", "templates/*.twig", "config/packages/probe.yaml", "./.custom/probe.html.twig"],
                trust_project_code=True,
                require_complete=True,
            )

        self.assertTrue(report.complete)
        self.assertEqual(4, len(report.diagnostics))
        by_path = {d.path: d for d in report.diagnostics}
        self.assertEqual(start_cp, by_path["src/Controller/ProbeController.php"].range.start.character)
        self.assertEqual("parameter.not_found", by_path["config/packages/probe.yaml"].code)
        self.assertEqual("route.not_found", by_path[".custom/probe.html.twig"].code)

        # Mid-scan file edit during check_project() fails closed instead of translating against a new revision.
        edits = [0]

        def mutating_project_run(*args, **kwargs):
            edits[0] += 1
            ctrl.write_text(f"<?php\n// edited while checker ran #{edits[0]}\n", encoding="utf-8")
            return subprocess.CompletedProcess([], 10, symfony_json_payload(diagnostics=diags), "")

        with patch.object(provider, "_resolve_binary", return_value="/fake/symfony-lsp"), \
             patch("symple_php_domain.symfony.subprocess.run", side_effect=mutating_project_run):
            with self.assertRaisesMessage(IncompleteAnalysisError, "changed"):
                provider.check_project(
                    self.root,
                    ["src/Controller", "templates/*.twig"],
                    trust_project_code=True,
                    require_complete=True,
                )
            incomplete = provider.check_project(
                self.root,
                ["src/Controller", "templates/*.twig"],
                trust_project_code=True,
                require_complete=False,
            )
            self.assertFalse(incomplete.complete)
            self.assertEqual((), incomplete.diagnostics)

    def test_resolve_service_binding_handles_aliases_consumers_cycles_and_freshness(self):
        self.make_symfony_workspace()
        ref_dir = self.root / ".symple/mago"
        ref_dir.mkdir(parents=True)
        (ref_dir / "container-reference.dev.json").write_text(json.dumps({
            "schema_version": "3",
            "environment": "dev",
            "scope": "compiled_container_autowiring",
            "definitions": {
                "App\\Consumer": {"class": "App\\Consumer", "arguments": ["App\\Contract"], "tags": []},
                "App\\LocalGateway": {
                    "class": "App\\LocalGateway",
                    "arguments": ["app.clock"],
                    "tags": {"kernel.event_listener": [{"event": "kernel.request"}]},
                },
                "app.clock": {"class": "App\\SystemClock", "arguments": [], "tags": []},
            },
            "aliases": {
                "App\\Contract": "App\\LocalGateway",
                "App\\LegacyContract": "App\\Contract",
                "App\\CycleA": "App\\CycleB",
                "App\\CycleB": "App\\CycleA",
            },
            "source_sha256": "a" * 64,
        }), encoding="utf-8")

        # Freshness verified before and after read.
        gen = "c" * 64
        with patch("symple_php_domain.container.preparation_generation", side_effect=[gen, gen]):
            report = resolve_service_binding(self.root, "\\App\\LegacyContract", trust_project_code=True)
        self.assertTrue(report.found)
        self.assertTrue(report.complete)
        self.assertEqual(gen, report.preparation_generation)
        self.assertEqual("App\\LocalGateway", report.service_id)
        self.assertEqual("App\\LocalGateway", report.resolved_class)
        self.assertEqual(("App\\LegacyContract", "App\\Contract", "App\\LocalGateway"), report.alias_chain)
        self.assertEqual("app.clock", report.dependencies[0].service_id)
        self.assertEqual("App\\SystemClock", report.dependencies[0].resolved_class)
        self.assertEqual("App\\Consumer", report.consumers[0].service_id)
        self.assertIn("kernel.event_listener", report.tags)

        # Alias cycle terminates cleanly without recursion error.
        with patch("symple_php_domain.container.preparation_generation", return_value=gen):
            cycle = resolve_service_binding(self.root, "App\\CycleA", trust_project_code=True)
        self.assertTrue(cycle.found)
        self.assertIsNone(cycle.service_id)
        self.assertEqual(("App\\CycleA", "App\\CycleB"), cycle.alias_chain)

        # Unprepared fails closed.
        with patch("symple_php_domain.container.preparation_generation", return_value=None):
            with self.assertRaisesMessage(IncompleteAnalysisError, "not prepared"):
                resolve_service_binding(self.root, "App\\Contract", trust_project_code=True)

        # Mid-read generation change fails closed.
        with patch("symple_php_domain.container.preparation_generation", side_effect=["a" * 64, "b" * 64]):
            with self.assertRaisesMessage(IncompleteAnalysisError, "changed"):
                resolve_service_binding(self.root, "App\\Contract", trust_project_code=True)

    def test_container_and_graph_queries_require_project_trust_before_verifying(self):
        with patch("symple_php_domain.freshness.subprocess.run") as run:
            with self.assertRaisesRegex(RuntimeError, "--trust-project-code"):
                resolve_service_binding(self.root, "App\\Gateway")
            with self.assertRaisesRegex(RuntimeError, "--trust-project-code"):
                graph_summary(self.root)
        run.assert_not_called()

    def test_graph_requires_current_metadata_and_consistent_completeness(self):
        path = self.root / ".symple/mago/symfony-graph.dev.json"
        path.parent.mkdir(parents=True)
        graph = {
            "schema_version": "1", "environment": "dev", "nodes": [], "edges": [],
            "graph_complete": True, "incomplete_files": [], "dynamic_edges": [], "sources": {"container": True},
        }
        self.enterContext(patch("symple_php_domain.graph.preparation_generation", return_value="a" * 64))
        path.write_text(json.dumps(graph))
        self.assertEqual(0, graph_summary(self.root, trust_project_code=True)["total_nodes"])

        for key in graph:
            with self.subTest(missing=key), self.assertRaisesMessage(IncompleteAnalysisError, "unsupported schema"):
                path.write_text(json.dumps({field: value for field, value in graph.items() if field != key}))
                graph_summary(self.root, trust_project_code=True)
        for override in (
            {"environment": "prod"}, {"schema_version": 1}, {"nodes": [{}]}, {"edges": {}},
            {"sources": {}}, {"dynamic_edges": None}, {"incomplete_files": [{}]},
            {"graph_complete": False}, {"graph_complete": 1},
        ):
            with self.subTest(invalid=override), self.assertRaisesMessage(IncompleteAnalysisError, "unsupported schema"):
                path.write_text(json.dumps(graph | override))
                graph_summary(self.root, trust_project_code=True)

    def test_symfony_graph_queries_nodes_neighbors_impact_and_fails_closed(self):
        self.make_symfony_workspace()
        graph_dir = self.root / ".symple/mago"
        graph_dir.mkdir(parents=True)
        (graph_dir / "symfony-graph.dev.json").write_text(json.dumps({
            "schema_version": "1",
            "environment": "dev",
            "nodes": {
                "service:App\\Consumer": {"id": "service:App\\Consumer", "kind": "service", "name": "App\\Consumer", "class": "App\\Consumer", "alias": False, "tags": {}},
                "service:App\\Contract": {"id": "service:App\\Contract", "kind": "service", "name": "App\\Contract", "class": "App\\LocalGateway", "alias": True, "alias_target": "service:App\\LocalGateway", "tags": {}},
                "service:App\\LocalGateway": {"id": "service:App\\LocalGateway", "kind": "service", "name": "App\\LocalGateway", "class": "App\\LocalGateway", "alias": False, "tags": {}},
                "symbol:App\\LocalGateway": {"id": "symbol:App\\LocalGateway", "kind": "symbol", "name": "App\\LocalGateway"},
                "route:app_home": {"id": "route:app_home", "kind": "route", "name": "app_home", "path": "/", "methods": ["GET"]},
                "symbol:App\\Controller\\HomeController::index": {"id": "symbol:App\\Controller\\HomeController::index", "kind": "symbol", "name": "App\\Controller\\HomeController::index"},
                "template:home.html.twig": {"id": "template:home.html.twig", "kind": "template", "name": "home.html.twig", "file": "templates/home.html.twig"},
                "template:base.html.twig": {"id": "template:base.html.twig", "kind": "template", "name": "base.html.twig", "file": "templates/base.html.twig"},
                "attribute:Symfony\\Component\\Routing\\Attribute\\Route": {"id": "attribute:Symfony\\Component\\Routing\\Attribute\\Route", "kind": "attribute", "name": "Symfony\\Component\\Routing\\Attribute\\Route"},
            },
            "edges": [
                {"from": "service:App\\Consumer", "to": "service:App\\Contract", "kind": "injects", "meta": {"position": 0}},
                {"from": "service:App\\Contract", "to": "service:App\\LocalGateway", "kind": "aliases"},
                {"from": "service:App\\LocalGateway", "to": "symbol:App\\LocalGateway", "kind": "implemented_by"},
                {"from": "route:app_home", "to": "symbol:App\\Controller\\HomeController::index", "kind": "handled_by"},
                {"from": "symbol:App\\Controller\\HomeController::index", "to": "attribute:Symfony\\Component\\Routing\\Attribute\\Route", "kind": "has_attribute"},
                {"from": "symbol:App\\Controller\\HomeController::index", "to": "template:home.html.twig", "kind": "renders"},
                {"from": "template:home.html.twig", "to": "template:base.html.twig", "kind": "extends"},
            ],
            "graph_complete": False,
            "incomplete_files": [{"file": "src/Broken.php", "kind": "php_ast", "reason": "Syntax error"}],
            "dynamic_edges": [{"from": "symbol:App\\Controller\\HomeController::index", "kind": "renders", "file": "src/Controller/HomeController.php", "line": 22}],
            "sources": {"container": True, "router": True, "php_ast": True, "twig_ast": True},
        }), encoding="utf-8")

        gen = "d" * 64
        verify = self.enterContext(patch("symple_php_domain.graph.preparation_generation", return_value=gen))
        summary = graph_summary(self.root, trust_project_code=True)
        self.assertEqual(2, verify.call_count)
        self.assertEqual(9, summary["total_nodes"])
        self.assertEqual(7, summary["total_edges"])
        self.assertFalse(summary["graph_complete"])
        self.assertEqual(1, len(summary["incomplete_files"]))
        self.assertEqual(1, len(summary["dynamic_edges"]))
        self.assertEqual(gen, summary["preparation_generation"])

        # Search by kind without scanning files (including attribute nodes).
        templates = search_graph_nodes(self.root, kind="template", trust_project_code=True)
        self.assertEqual(["template:base.html.twig", "template:home.html.twig"], [n["id"] for n in templates["nodes"]])
        attrs = search_graph_nodes(self.root, kind="attribute", trust_project_code=True)
        self.assertEqual(["attribute:Symfony\\Component\\Routing\\Attribute\\Route"], [n["id"] for n in attrs["nodes"]])
        self.assertFalse(attrs["graph_complete"])
        self.assertEqual(1, attrs["incomplete_files_count"])
        self.assertEqual(1, attrs["dynamic_edges_count"])

        # Resolve node by ID and bare name.
        node_rep = resolve_graph_node(self.root, "app_home", trust_project_code=True)
        self.assertTrue(node_rep["found"])
        self.assertEqual("route:app_home", node_rep["node"]["id"])
        self.assertEqual("handled_by", node_rep["outgoing"][0]["kind"])

        # Multi-hop forward neighbors: route -> controller -> (attribute, home.html.twig -> base.html.twig).
        fwd = traverse_graph(self.root, "route:app_home", direction="out", depth=3, trust_project_code=True)
        fwd_ids = {n["id"] for n in fwd["nodes"]}
        self.assertEqual(
            {
                "route:app_home",
                "symbol:App\\Controller\\HomeController::index",
                "attribute:Symfony\\Component\\Routing\\Attribute\\Route",
                "template:home.html.twig",
                "template:base.html.twig",
            },
            fwd_ids,
        )
        self.assertEqual(1, len(fwd["dynamic_edges"]))
        self.assertEqual("renders", fwd["dynamic_edges"][0]["kind"])

        # Incoming blast-radius impact: symbol:App\LocalGateway -> service:LocalGateway -> service:Contract -> service:Consumer.
        imp = traverse_graph(self.root, "symbol:App\\LocalGateway", action="impact", depth=3, trust_project_code=True)
        imp_ids = {n["id"] for n in imp["nodes"]}
        self.assertEqual(
            {"symbol:App\\LocalGateway", "service:App\\LocalGateway", "service:App\\Contract", "service:App\\Consumer"},
            imp_ids,
        )

        # Fail closed when unprepared or when preparation changes mid-read.
        with patch("symple_php_domain.graph.preparation_generation", return_value=None):
            with self.assertRaisesMessage(IncompleteAnalysisError, "not prepared"):
                graph_summary(self.root, trust_project_code=True)
        with patch("symple_php_domain.graph.preparation_generation", side_effect=["a" * 64, "b" * 64]):
            with self.assertRaisesMessage(IncompleteAnalysisError, "changed"):
                resolve_graph_node(self.root, "route:app_home", trust_project_code=True)

        # Input validation (including negative depth, invalid limits, and truncation).
        with self.assertRaises(ValueError):
            search_graph_nodes(self.root, kind="bogus", trust_project_code=True)
        with self.assertRaises(ValueError):
            traverse_graph(self.root, "route:app_home", depth=99, trust_project_code=True)
        with self.assertRaises(ValueError):
            traverse_graph(self.root, "route:app_home", depth=-1, trust_project_code=True)
        with self.assertRaises(ValueError):
            traverse_graph(self.root, "route:app_home", depth=0, trust_project_code=True)
        with self.assertRaises(ValueError):
            traverse_graph(self.root, "route:app_home", limit=0, trust_project_code=True)
        with self.assertRaises(ValueError):
            traverse_graph(self.root, "route:app_home", limit=-1, trust_project_code=True)
        truncated = traverse_graph(self.root, "route:app_home", direction="out", depth=3, limit=2, trust_project_code=True)
        self.assertTrue(truncated["truncated"])
        self.assertEqual(2, len(truncated["nodes"]))

        # Cross-layer live Markdown doc references on impact without touching preparation.
        (self.root / "docs").mkdir(exist_ok=True)
        (self.root / "docs/ROUTES.md").write_text(
            "# Routes\n\n## Home Entry\n\nRoute `route:app_home` renders `template:home.html.twig`.\n",
            encoding="utf-8",
        )
        base_impact = traverse_graph(self.root, "template:base.html.twig", action="impact", depth=3, trust_project_code=True)
        self.assertEqual("docs/ROUTES.md", base_impact["doc_references"][0]["file"])
        self.assertEqual("home-entry", base_impact["doc_references"][0]["slug"])

    def test_allow_regex_search_reads_composer_extra_opt_in(self):
        self.make_symfony_workspace()
        self.assertFalse(allow_regex_search(self.root))
        (self.root / "composer.json").write_text(
            json.dumps({"name": "fixture/app", "extra": {"symple": {"allow-regex-search": True}}}),
            encoding="utf-8",
        )
        self.assertTrue(allow_regex_search(self.root))

    def test_docs_ast_list_outline_read_search_links_and_references(self):
        self.make_symfony_workspace()
        (self.root / "docs").mkdir(exist_ok=True)
        (self.root / "README.md").write_text(
            "# Demo\n\n## Guide\n\n```sh\n# not a heading\n```\n\nSee [Arch](docs/ARCH.md#flow) and [Bad](docs/ARCH.md#missing).\n\n### Sub\n\nKeep me.\n",
            encoding="utf-8",
        )
        (self.root / "docs/ARCH.md").write_text(
            "# Architecture\n\n## Flow\n\nUses `route:app_checkout` and `App\\Service\\Mailer`.\n",
            encoding="utf-8",
        )

        listed = list_docs(self.root)
        self.assertEqual(["README.md", "docs/ARCH.md"], [d["path"] for d in listed["documents"]])
        outline = doc_outline(self.root, "README.md")
        self.assertEqual(["demo", "guide", "sub"], [s["slug"] for s in outline["sections"]])

        sec = read_doc_section(self.root, "README.md#guide", include_subsections=False)
        self.assertTrue(sec["found"])
        self.assertNotIn("Keep me.", sec["section"]["content"])

        found = search_docs(self.root, "route:app_checkout")
        self.assertEqual("code_span_exact", found["matches"][0]["match_kind"])
        self.assertEqual("docs/ARCH.md", found["matches"][0]["path"])

        broken = check_doc_links(self.root, broken_only=True)
        self.assertEqual(1, broken["broken_count"])
        self.assertEqual("docs/ARCH.md#missing", broken["links"][0]["target"])

        refs = doc_references(self.root, "route:app_checkout")
        self.assertEqual("docs/ARCH.md", refs["references"][0]["file"])

    def test_docs_section_edits_and_duplicate_suffixed_headings_preserve_siblings(self):
        self.make_symfony_workspace()
        (self.root / "docs").mkdir(exist_ok=True)
        (self.root / "README.md").write_text(
            "# Demo\n\n## Guide\n\nOld guide.\n\n### Sub\n\nKeep me.\n",
            encoding="utf-8",
        )
        replace_doc_section(self.root, "README.md", "guide", "Replaced body.", include_subsections=False)
        updated_readme = (self.root / "README.md").read_text(encoding="utf-8")
        self.assertIn("Replaced body.", updated_readme)
        self.assertIn("### Sub", updated_readme)

        (self.root / "docs/DUPS.md").write_text(
            "# Dups\n\n## Overview\n\nFirst body.\n\n## Overview-1\n\nSuffixed body.\n\n## Overview\n\nSecond body.\n",
            encoding="utf-8",
        )
        slugs = [s["slug"] for s in doc_outline(self.root, "docs/DUPS.md")["sections"]]
        self.assertEqual(len(slugs), len(set(slugs)))
        self.assertEqual(["dups", "overview", "overview-1", "overview-2"], slugs)

        ins1 = insert_doc_section(self.root, "docs/DUPS.md", "Overview", "Third body.", after_heading="overview-2")
        self.assertEqual("overview-3", ins1["slug"])
        ins2 = insert_doc_section(self.root, "docs/DUPS.md", "Overview-1", "Second suffixed.", after_heading=ins1["slug"])
        self.assertEqual("overview-1-1", ins2["slug"])

        replace_doc_section(self.root, "docs/DUPS.md", ins1["slug"], "Updated third body.")
        dups_after = (self.root / "docs/DUPS.md").read_text(encoding="utf-8")
        self.assertIn("First body.", dups_after)
        self.assertIn("Suffixed body.", dups_after)
        self.assertIn("Second body.", dups_after)
        self.assertIn("Updated third body.", dups_after)
        self.assertNotIn("Third body.", dups_after)
        self.assertIn("Second suffixed.", dups_after)

        with self.assertRaisesMessage(ValueError, "Ambiguous"):
            replace_doc_section(self.root, "docs/DUPS.md", "Overview", "Should fail.")

    def test_docs_ast_ignores_multiline_html_comments_in_outline_links_and_edits(self):
        self.make_symfony_workspace()
        (self.root / "docs").mkdir(exist_ok=True)
        (self.root / "docs/COMMENTS.md").write_text(
            "# Guide\n\n<!-- marker -->\n\n## Live\n\nMention `<!--` inline.\n\n<!--\n## Hidden\n\nHidden Setext\n=============\n[dead](NOPE.md)\n-->\n\nTail.\n\n## End\n\nDone.\n",
            encoding="utf-8",
        )
        self.assertEqual(["guide", "live", "end"], [s["slug"] for s in doc_outline(self.root, "docs/COMMENTS.md")["sections"]])
        self.assertEqual(0, check_doc_links(self.root, path="docs/COMMENTS.md", broken_only=True)["broken_count"])
        replace_doc_section(self.root, "docs/COMMENTS.md", "live", "Updated.", include_subsections=False)
        comments_after = (self.root / "docs/COMMENTS.md").read_text(encoding="utf-8")
        self.assertIn("Updated.", comments_after)
        self.assertNotIn("## Hidden", comments_after)
        self.assertIn("## End\n\nDone.", comments_after)

    def test_yaml_config_ast_outline_wildcard_query_and_secrets_exclusion(self):
        self.make_symfony_workspace()
        (self.root / "config/packages").mkdir(parents=True, exist_ok=True)
        (self.root / "config/secrets/dev").mkdir(parents=True, exist_ok=True)
        (self.root / "config/packages/messenger.yaml").write_text(
            "framework:\n  messenger:\n    routing:\n      App\\Message\\OrderPlaced: async\n",
            encoding="utf-8",
        )
        (self.root / "config/secrets/dev/key.yaml").write_text("secret: hidden_value\n", encoding="utf-8")
        yaml_outline = config_outline(self.root)
        self.assertEqual(1, yaml_outline["files_scanned"])
        yaml_hits = query_yaml_ast(self.root, key_path="framework.*.routing", value="async")
        self.assertEqual(1, yaml_hits["total"])
        self.assertEqual("framework.messenger.routing.App\\Message\\OrderPlaced", yaml_hits["matches"][0]["key_path"])
        self.assertEqual(0, query_yaml_ast(self.root, value="hidden_value")["total"])

    def test_twenty_graph_kinds_and_intelligence_bridge_trust_and_validation(self):
        self.assertEqual(20, len(VALID_KINDS))
        for kind in ("translation", "stimulus", "workflow", "firewall", "env_var", "test"):
            self.assertIn(kind, VALID_KINDS)

        # Trust boundary enforced before invoking PHP CLI subprocess.
        with self.assertRaises(RuntimeError):
            intel_briefing(self.root, trust_project_code=False)
        with self.assertRaises(RuntimeError):
            refactor_cross_layer(self.root, "rename-route", "a", "b", trust_project_code=False)

        # Input validation fails fast before invoking subprocess.
        with self.assertRaises(ValueError):
            intel_anomalies(self.root, limit=999, trust_project_code=True)
        with self.assertRaises(ValueError):
            intel_trace(self.root, "   ", trust_project_code=True)
        with self.assertRaises(ValueError):
            intel_simulate(self.root, [], trust_project_code=True)
        with self.assertRaises(ValueError):
            intel_evolution(self.root, limit=0, trust_project_code=True)

        # Subprocess envelope parsing handles exit code 2 (incomplete) cleanly for invariants/refactor.
        fake_bin = self.root / "bin/symple"
        fake_bin.parent.mkdir(parents=True, exist_ok=True)
        fake_bin.write_text("#!/usr/bin/env php\n", encoding="utf-8")
        fake_payload = {
            "operation": "refactor",
            "status": "incomplete",
            "summary": "Dynamic warning",
            "data": {
                "status": "incomplete",
                "applied": False,
                "requires_dynamic_acknowledgement": True,
                "dynamic_warnings": [{"kind": "references_route", "file": "src/A.php", "line": 10}],
            },
        }
        with patch("symple_php_domain.intelligence.subprocess.run") as run_mock:
            run_mock.return_value = subprocess.CompletedProcess(
                ["php"], 2, json.dumps(fake_payload), ""
            )
            res = refactor_cross_layer(
                self.root,
                "rename-route",
                "app_old",
                "app_new",
                apply=True,
                trust_project_code=True,
                php_binary="/usr/bin/php",
            )
        self.assertTrue(res["requires_dynamic_acknowledgement"])
        self.assertFalse(res["applied"])


if __name__ == "__main__":
    unittest.main()
