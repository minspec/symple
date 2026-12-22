"""Cross-language contract & epistemic honesty tests for `symple-php-domain`."""
from __future__ import annotations

import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

REPO_ROOT = Path(__file__).resolve().parents[2]
DEV_DIR = REPO_ROOT / "dev"
DOMAIN_SRC = REPO_ROOT / "resources/mago/serena/domain/src"
for extra in (DEV_DIR, DOMAIN_SRC):
    if str(extra) not in sys.path:
        sys.path.insert(0, str(extra))

from conf_graph import load_config_graph  # noqa: E402

import symple_php_domain.diagnostics as diagnostics_mod
import symple_php_domain.graph as graph_mod
import symple_php_domain.intelligence as intel_mod
import symple_php_domain.models as models_mod
from symple_php_domain.diagnostics import compose_file_diagnostics
from symple_php_domain.docs import doc_references_for_targets
from symple_php_domain.graph import VALID_KINDS, resolve_graph_candidates, resolve_graph_node
from symple_php_domain.models import Diagnostic, IncompleteAnalysisError, Position, Range
from symple_php_domain.symfony import SymfonyDiagnosticsProvider

PHP_BINARY = shutil.which("php") or "php"


def _run_php_json(code: str, *args: str) -> dict:
    proc = subprocess.run(
        [PHP_BINARY, "-r", code, "--", str(REPO_ROOT), *args],
        cwd=REPO_ROOT, capture_output=True, text=True, timeout=60, check=False,
    )
    if proc.returncode != 0:
        raise AssertionError(f"PHP helper failed (exit {proc.returncode}):\n{proc.stdout}\n{proc.stderr}")
    return json.loads(proc.stdout)


def _get_diagnostics_observation_cls():
    cls = getattr(diagnostics_mod, "DiagnosticsObservation", None) or getattr(models_mod, "DiagnosticsObservation", None)
    assert cls is not None
    return cls


class PortsAndContractsTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name).resolve()

    def test_cross_language_20_kind_priority_and_ambiguity_parity(self):
        contract = load_config_graph(REPO_ROOT).data("conf.contracts.resolution")
        order = list(contract["kind_priority"])
        expected_rank = {kind: idx for idx, kind in enumerate(order)}

        self.assertEqual(20, len(order))
        self.assertEqual(set(order), set(VALID_KINDS))
        self.assertEqual(expected_rank, dict(graph_mod._KIND_PRIORITY))

        # O(N) adjacent pairs prove total ordering + full 20-way fwd/rev proves permutation invariance.
        for idx in range(len(order) - 1):
            hi, lo = order[idx], order[idx + 1]
            hi_id, lo_id = f"{hi}:shared", f"{lo}:shared"
            for nodes_map in (
                {lo_id: {"id": lo_id, "kind": lo, "name": "shared"}, hi_id: {"id": hi_id, "kind": hi, "name": "shared"}},
                {hi_id: {"id": hi_id, "kind": hi, "name": "shared"}, lo_id: {"id": lo_id, "kind": lo, "name": "shared"}},
            ):
                primary, related = resolve_graph_candidates(nodes_map, "shared")
                self.assertEqual((hi_id, [lo_id]), (primary, related))

        fwd = {f"{k}:all": {"id": f"{k}:all", "kind": k, "name": "all"} for k in order}
        rev = {f"{k}:all": {"id": f"{k}:all", "kind": k, "name": "all"} for k in reversed(order)}
        expected_ids = [f"{k}:all" for k in order]
        for nodes_map in (fwd, rev):
            primary, related = resolve_graph_candidates(nodes_map, "all")
            self.assertEqual(expected_ids[0], primary)
            self.assertEqual(expected_ids[1:], related)

        cases = list(contract["discriminating_collisions"])
        control = dict(contract["single_node_control"])
        php_probe = r"""
require $argv[1] . '/vendor/autoload.php';
use Minspec\Symple\ApplicationIntelligence;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\SymfonyGraph;
use Minspec\Symple\Tests\Support\ConfigGraph;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;

$appRoot = $argv[2];
$contract = ConfigGraph::load($argv[1])->data('conf.contracts.resolution');
$fixture = new PreparedWorkspaceFixture($appRoot);
$fixture->writeBaseSkeleton('acme/py-php-parity', composerOverrides: ['autoload' => []])
    ->publishPrepared(publishGraph: false, preparationId: str_repeat('a', 32));
$paths = PreparationSnapshot::pathsFor();
$referenceSha = hash_file('sha256', $appRoot . '/' . $paths['reference']);
$inputsSnapshot = (new PreparationSnapshot())->snapshot($appRoot, 'vendor');
$graph = new SymfonyGraph();
$intel = new ApplicationIntelligence();
$results = [];
foreach ($contract['discriminating_collisions'] as $case) {
    $nodes = [];
    foreach ($case['kinds'] as $kind) {
        $id = $kind . ':' . $case['query'];
        $nodes[$id] = ['id' => $id, 'kind' => $kind, 'name' => $case['query']];
    }
    $fixture->publishRawGraph(nodes: $nodes, referenceSha256: $referenceSha, inputsSnapshot: $inputsSnapshot, preparationId: str_repeat('a', 32));
    $g = $graph->query($appRoot, action: 'node', query: $case['query'], includeDocs: false);
    $t = $intel->query($appRoot, action: 'trace', options: ['query' => $case['query']]);
    $results[$case['id']] = [
        'graph' => ['found' => $g['found'] ?? false, 'primary' => $g['node']['id'] ?? null, 'ambiguous' => $g['ambiguous'] ?? null, 'candidates' => $g['candidates'] ?? [], 'related' => $g['related'] ?? []],
        'trace' => ['found' => $t['found'] ?? false, 'primary' => $t['root']['id'] ?? null, 'ambiguous' => $t['ambiguous'] ?? null, 'candidates' => $t['candidates'] ?? [], 'related' => $t['related'] ?? []],
    ];
}
$ctrl = $contract['single_node_control'];
$fixture->publishRawGraph(nodes: [$ctrl['expected_id'] => ['id' => $ctrl['expected_id'], 'kind' => $ctrl['kind'], 'name' => $ctrl['query']]], referenceSha256: $referenceSha, inputsSnapshot: $inputsSnapshot, preparationId: str_repeat('a', 32));
$sg = $graph->query($appRoot, action: 'node', query: $ctrl['query'], includeDocs: false);
$st = $intel->query($appRoot, action: 'trace', options: ['query' => $ctrl['query']]);
echo json_encode(['valid_kinds' => SymfonyGraph::VALID_KINDS, 'kind_priority' => SymfonyGraph::KIND_PRIORITY, 'cases' => $results, 'single_graph_ambiguous' => $sg['ambiguous'] ?? null, 'single_trace_ambiguous' => $st['ambiguous'] ?? null], JSON_THROW_ON_ERROR);
"""
        php_root = self.root / "php_app"
        php_root.mkdir(parents=True)
        php_data = _run_php_json(php_probe, str(php_root))
        self.assertEqual(set(order), set(php_data["valid_kinds"]))
        self.assertEqual(expected_rank, php_data["kind_priority"])

        py_root = self.root / "py_app"
        graph_file = py_root / ".symple/mago/symfony-graph.dev.json"
        graph_file.parent.mkdir(parents=True)
        gen = "d" * 64

        for case in cases:
            nodes = {f"{k}:{case['query']}": {"id": f"{k}:{case['query']}", "kind": k, "name": case["query"]} for k in case["kinds"]}
            graph_file.write_text(json.dumps({"schema_version": "1", "environment": "dev", "nodes": nodes, "edges": [], "graph_complete": True, "incomplete_files": [], "dynamic_edges": [], "sources": {"container": True}}), encoding="utf-8")
            py_res = resolve_graph_node(py_root, case["query"], include_docs=False, generation_override=gen)
            php_case = php_data["cases"][case["id"]]
            expected_candidates = list(case["expected_candidates"])
            expected_related = expected_candidates[1:]
            for surface, obs in (
                ("python_graph", {"found": bool(py_res.get("found")), "primary": (py_res.get("node") or {}).get("id"), "ambiguous": py_res.get("ambiguous"), "candidates": py_res.get("candidates"), "related": py_res.get("related")}),
                ("symfony_graph", php_case["graph"]),
                ("intelligence_trace", php_case["trace"]),
            ):
                with self.subTest(case=case["id"], surface=surface):
                    self.assertTrue(obs["found"])
                    self.assertEqual(case["expected_primary"], obs["primary"])
                    self.assertIs(True, obs["ambiguous"])
                    self.assertEqual(expected_candidates, obs["candidates"])
                    self.assertEqual(expected_related, obs["related"])

        graph_file.write_text(json.dumps({"schema_version": "1", "environment": "dev", "nodes": {control["expected_id"]: {"id": control["expected_id"], "kind": control["kind"], "name": control["query"]}}, "edges": [], "graph_complete": True, "incomplete_files": [], "dynamic_edges": [], "sources": {"container": True}}), encoding="utf-8")
        py_single = resolve_graph_node(py_root, control["query"], include_docs=False, generation_override=gen)
        self.assertIs(False, php_data["single_graph_ambiguous"])
        self.assertIs(False, php_data["single_trace_ambiguous"])
        self.assertIs(False, py_single.get("ambiguous"))

    def test_cross_language_20_kind_docs_expansion_parity(self):
        raw_cases = load_config_graph(REPO_ROOT).ref("conf.contracts.resolution#docs_target_expansion")
        cases = {kind: (entry["target"], entry["bare_span"]) for kind, entry in raw_cases.items()}
        self.assertEqual(set(cases.keys()), set(VALID_KINDS))

        docs_app = self.root / "docs_app"
        (docs_app / "docs").mkdir(parents=True)
        (docs_app / "composer.json").write_text(json.dumps({"name": "acme/docs"}) + "\n", encoding="utf-8")
        for idx, (kind, (_, bare_span)) in enumerate(sorted(cases.items()), start=1):
            (docs_app / "docs" / f"{kind}.md").write_text(f"# Entry {idx:02d}\n\nRef `{bare_span}`.\n", encoding="utf-8")

        targets = [target for target, _ in cases.values()]
        php_docs = _run_php_json(
            "require $argv[1] . '/vendor/autoload.php'; $d = new Minspec\\Symple\\DocsIndex(); $t = json_decode($argv[3], true, 32, JSON_THROW_ON_ERROR); "
            "$p = []; foreach ($t as $x) { $p[$x] = $d->referencesForTargets($argv[2], [$x]); } "
            "echo json_encode(['per_target' => $p, 'combined' => $d->referencesForTargets($argv[2], $t, 200)], JSON_THROW_ON_ERROR);",
            str(docs_app),
            json.dumps(targets),
        )
        for kind, (target, bare_span) in cases.items():
            py_hits = doc_references_for_targets(docs_app, [target])
            self.assertEqual(php_docs["per_target"][target], py_hits, target)
            self.assertEqual(1, len([h for h in py_hits if h["file"] == f"docs/{kind}.md"]), bare_span)
        self.assertEqual(php_docs["combined"], doc_references_for_targets(docs_app, targets, limit=200))

    def test_diagnostics_epistemic_honesty_with_observation_and_publication_versions(self):
        DiagnosticsObservation = _get_diagnostics_observation_cls()
        (self.root / "composer.json").write_text("{}\n", encoding="utf-8")
        (self.root / "src").mkdir(parents=True, exist_ok=True)
        (self.root / "src/Sample.php").write_text("<?php\ndeclare(strict_types=1);\nfunction ok(): int { return 1; }\n", encoding="utf-8")
        sf_unused = SymfonyDiagnosticsProvider(binary="/nonexistent/symfony-lsp")

        complete_report = compose_file_diagnostics(
            self.root, "src/Sample.php",
            mago_supplier=lambda _: DiagnosticsObservation(diagnostics=(), completeness="complete", document_version=3, published_version=3),
            symfony_provider=sf_unused, trust_project_code=True, require_complete=True,
        )
        self.assertTrue(complete_report.complete)
        self.assertEqual("ready", {p.provider: p for p in complete_report.providers}["mago"].state)

        for label, supplier in (
            ("published_version_none", lambda _: DiagnosticsObservation(diagnostics=(), completeness="complete", document_version=3, published_version=None)),
            ("completeness_unknown", lambda _: DiagnosticsObservation(diagnostics=(), completeness="unknown", document_version=3, published_version=3)),
            ("supplier_returns_none", lambda _: None),
            ("stale_publication_version", lambda _: DiagnosticsObservation(diagnostics=(), completeness="complete", document_version=4, published_version=3)),
        ):
            with self.subTest(case=label):
                with self.assertRaises(IncompleteAnalysisError):
                    compose_file_diagnostics(self.root, "src/Sample.php", mago_supplier=supplier, symfony_provider=sf_unused, trust_project_code=True, require_complete=True)
                partial = compose_file_diagnostics(self.root, "src/Sample.php", mago_supplier=supplier, symfony_provider=sf_unused, trust_project_code=True, require_complete=False)
                self.assertFalse(partial.complete)
                self.assertEqual("unknown", {p.provider: p for p in partial.providers}["mago"].state)

        stale_diag = Diagnostic(path="src/Sample.php", range=Range(Position(2, 0), Position(2, 10)), severity=2, code="unused-variable", source="mago", message="Stale warning")
        stale_with_diag = compose_file_diagnostics(
            self.root, "src/Sample.php",
            mago_supplier=lambda _: DiagnosticsObservation(diagnostics=(stale_diag,), completeness="complete", document_version=4, published_version=3),
            symfony_provider=sf_unused, trust_project_code=True, require_complete=False,
        )
        self.assertFalse(stale_with_diag.complete)
        self.assertEqual((stale_diag,), stale_with_diag.diagnostics)

    def test_intelligence_overlay_drift_calibrate_trust_validation_and_delegation(self):
        with patch("symple_php_domain.intelligence.subprocess.run") as run_mock:
            for fn in (intel_mod.intel_overlay, intel_mod.intel_drift, intel_mod.intel_calibrate):
                with self.assertRaises(RuntimeError) as ctx:
                    fn(self.root, trust_project_code=False)
                self.assertIn("--trust-project-code", str(ctx.exception))
            for bad in (["not-a-dict"], {"../escape.php": "<?php"}, {"/abs/path.php": "<?php"}, {"src/Ok.php": 123}, {"": "<?php"}):
                with self.assertRaises(ValueError):
                    intel_mod.intel_overlay(self.root, buffers=bad, trust_project_code=True)
                with self.assertRaises(ValueError):
                    intel_mod.intel_drift(self.root, buffers=bad, trust_project_code=True)
            run_mock.assert_not_called()

        fake_bin = self.root / "bin/symple"
        fake_bin.parent.mkdir(parents=True, exist_ok=True)
        fake_bin.write_text("#!/usr/bin/env php\n", encoding="utf-8")
        buffers = {"src/Controller/OrderController.php": "<?php\n// edited\n"}
        for action, fn, extra in (
            ("overlay", intel_mod.intel_overlay, {"buffers": buffers}),
            ("drift", intel_mod.intel_drift, {"buffers": buffers}),
            ("calibrate", intel_mod.intel_calibrate, {}),
        ):
            envelope = {"operation": "intel", "status": "completed", "data": {"action": action}}
            with patch("symple_php_domain.intelligence.subprocess.run", return_value=subprocess.CompletedProcess(["php"], 0, json.dumps(envelope), "")) as m:
                res = fn(self.root, trust_project_code=True, php_binary="/usr/bin/php", **extra)
            self.assertEqual(action, res["action"])
            cmd = m.call_args.args[0]
            self.assertIn(action, cmd)
            if extra:
                flag = next(a for a in cmd if a.startswith("--buffers="))
                self.assertEqual(buffers, json.loads(flag.split("=", 1)[1]))


if __name__ == "__main__":
    unittest.main()
