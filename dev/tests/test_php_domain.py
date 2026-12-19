"""Host-independent unit tests for `symple-php-domain` (must run with zero Serena imports)."""
from __future__ import annotations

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

import symple_php_domain
from symple_php_domain.diagnostics import compose_file_diagnostics
from symple_php_domain.models import Diagnostic, IncompleteAnalysisError, Position, Range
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
            "require": {"symfony/framework-bundle": "^8.0"},
        }))
        (self.root / "src/Controller").mkdir(parents=True, exist_ok=True)
        (self.root / "templates").mkdir(parents=True, exist_ok=True)

    def test_domain_imports_without_serena_or_solidlsp(self):
        for forbidden in ("serena", "solidlsp"):
            self.assertNotIn(forbidden, sys.modules)
        self.assertTrue(symple_php_domain.OPERATION_CONTRACTS)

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
            mago_supplier=lambda _: [mago_diag],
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
                mago_supplier=lambda _: [mago_diag],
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
        with self.assertRaisesRegex(IncompleteAnalysisError, "unavailable"):
            compose_file_diagnostics(
                self.root,
                "src/Controller/ProbeController.php",
                mago_supplier=lambda _: [],
                symfony_provider=provider,
                trust_project_code=True,
                require_complete=True,
            )
        report = compose_file_diagnostics(
            self.root,
            "src/Controller/ProbeController.php",
            mago_supplier=lambda _: [],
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
            with self.assertRaisesRegex(IncompleteAnalysisError, "Kernel failed to boot"):
                compose_file_diagnostics(
                    self.root,
                    "src/Controller/ProbeController.php",
                    mago_supplier=lambda _: [],
                    symfony_provider=provider,
                    trust_project_code=True,
                    require_complete=True,
                )
            partial = compose_file_diagnostics(
                self.root,
                "src/Controller/ProbeController.php",
                mago_supplier=lambda _: [],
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
            with self.assertRaisesRegex(IncompleteAnalysisError, "Source-only"):
                compose_file_diagnostics(
                    self.root,
                    "src/Controller/ProbeController.php",
                    mago_supplier=lambda _: [],
                    symfony_provider=provider,
                    trust_project_code=True,
                    source_only=True,
                    require_complete=True,
                )
            labeled = compose_file_diagnostics(
                self.root,
                "src/Controller/ProbeController.php",
                mago_supplier=lambda _: [],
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
            with self.assertRaisesRegex(IncompleteAnalysisError, "changed"):
                compose_file_diagnostics(
                    self.root,
                    "src/Controller/ProbeController.php",
                    mago_supplier=lambda _: [],
                    symfony_provider=provider,
                    trust_project_code=True,
                    require_complete=True,
                )

    def test_runtime_symfony_diagnostics_require_project_trust(self):
        self.make_symfony_workspace()
        (self.root / "src/Controller/ProbeController.php").write_text("<?php\n")
        provider = SymfonyDiagnosticsProvider(binary="/fake/symfony-lsp")
        with self.assertRaisesRegex(RuntimeError, "--trust-project-code"):
            compose_file_diagnostics(
                self.root,
                "src/Controller/ProbeController.php",
                mago_supplier=lambda _: [],
                symfony_provider=provider,
                trust_project_code=False,
                require_complete=True,
            )


if __name__ == "__main__":
    unittest.main()
