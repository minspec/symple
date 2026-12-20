"""Cross-language contract & epistemic honesty tests for `symple-php-domain`."""
from __future__ import annotations

from itertools import combinations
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
from testkit.contracts import evaluate_resolution_observation  # noqa: E402
from testkit.ports import ResolutionObservation  # noqa: E402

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
        cwd=REPO_ROOT,
        capture_output=True,
        text=True,
        timeout=60,
        check=False,
    )
    if proc.returncode != 0:
        raise AssertionError(
            f"PHP helper failed (exit {proc.returncode}):\nSTDOUT:\n{proc.stdout}\nSTDERR:\n{proc.stderr}"
        )
    return json.loads(proc.stdout)


def _get_diagnostics_observation_cls():
    cls = getattr(diagnostics_mod, "DiagnosticsObservation", None) or getattr(
        models_mod, "DiagnosticsObservation", None
    )
    if cls is None:
        raise AssertionError(
            "DiagnosticsObservation is not defined in symple_php_domain.diagnostics or symple_php_domain.models."
        )
    return cls


class PortsAndContractsTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.root = Path(temporary.name).resolve()

    def test_cross_language_190_pair_priority_and_ambiguity_parity(self):
        resolution_contract = load_config_graph(REPO_ROOT).data("conf.contracts.resolution")
        authoritative_order = list(resolution_contract["kind_priority"])
        expected_rank = {kind: idx for idx, kind in enumerate(authoritative_order)}

        # 1. Verify BOTH Python and PHP match the INDEPENDENT priority specification in dev/conf/contracts/resolution.yml.
        self.assertEqual(20, len(authoritative_order))
        self.assertEqual(set(authoritative_order), set(VALID_KINDS))
        self.assertEqual(
            expected_rank,
            dict(graph_mod._KIND_PRIORITY),
            "Python symple_php_domain.graph._KIND_PRIORITY diverged from dev/conf/contracts/resolution.yml.",
        )

        # 2. Exhaustive 190-pair x 2-insertion-order proof at Python's pure in-memory resolution boundary.
        all_pairs = list(combinations(authoritative_order, 2))
        self.assertEqual(190, len(all_pairs))
        for higher_kind, lower_kind in all_pairs:
            higher_id = f"{higher_kind}:shared_target"
            lower_id = f"{lower_kind}:shared_target"
            higher_node = {"id": higher_id, "kind": higher_kind, "name": "shared_target"}
            lower_node = {"id": lower_id, "kind": lower_kind, "name": "shared_target"}
            for nodes_map in ({lower_id: lower_node, higher_id: higher_node}, {higher_id: higher_node, lower_id: lower_node}):
                primary, related = resolve_graph_candidates(nodes_map, "shared_target")
                self.assertEqual(higher_id, primary)
                self.assertEqual([lower_id], related)

        # 3. Discriminating end-to-end collisions + unique control across PHP SymfonyGraph, PHP trace, and Python resolve_graph_node.
        cases = list(resolution_contract["discriminating_collisions"])
        control = dict(resolution_contract["single_node_control"])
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
        'graph' => [
            'found' => $g['found'] ?? false,
            'primary' => $g['node']['id'] ?? null,
            'ambiguous' => $g['ambiguous'] ?? null,
            'candidates' => $g['candidates'] ?? [],
            'related' => $g['related'] ?? [],
        ],
        'trace' => [
            'found' => $t['found'] ?? false,
            'primary' => $t['root']['id'] ?? null,
            'ambiguous' => $t['ambiguous'] ?? null,
            'candidates' => $t['candidates'] ?? [],
            'related' => $t['related'] ?? [],
        ],
    ];
}

$ctrl = $contract['single_node_control'];
$fixture->publishRawGraph(
    nodes: [$ctrl['expected_id'] => ['id' => $ctrl['expected_id'], 'kind' => $ctrl['kind'], 'name' => $ctrl['query']]],
    referenceSha256: $referenceSha,
    inputsSnapshot: $inputsSnapshot,
    preparationId: str_repeat('a', 32),
);
$singleGraph = $graph->query($appRoot, action: 'node', query: $ctrl['query'], includeDocs: false);
$singleTrace = $intel->query($appRoot, action: 'trace', options: ['query' => $ctrl['query']]);

echo json_encode([
    'valid_kinds' => SymfonyGraph::VALID_KINDS,
    'kind_priority' => SymfonyGraph::KIND_PRIORITY,
    'cases' => $results,
    'single_graph_ambiguous' => $singleGraph['ambiguous'] ?? null,
    'single_trace_ambiguous' => $singleTrace['ambiguous'] ?? null,
], JSON_THROW_ON_ERROR);
"""
        php_root = self.root / "php_app"
        php_root.mkdir(parents=True)
        php_data = _run_php_json(php_probe, str(php_root))
        self.assertEqual(set(authoritative_order), set(php_data["valid_kinds"]))
        self.assertEqual(expected_rank, php_data["kind_priority"])

        py_root = self.root / "py_app"
        graph_dir = py_root / ".symple/mago"
        graph_dir.mkdir(parents=True)
        graph_file = graph_dir / "symfony-graph.dev.json"
        gen = "d" * 64

        for case in cases:
            nodes = {
                f"{kind}:{case['query']}": {"id": f"{kind}:{case['query']}", "kind": kind, "name": case["query"]}
                for kind in case["kinds"]
            }
            graph_file.write_text(
                json.dumps({
                    "schema_version": "1",
                    "environment": "dev",
                    "nodes": nodes,
                    "edges": [],
                    "graph_complete": True,
                    "incomplete_files": [],
                    "dynamic_edges": [],
                    "sources": {"container": True},
                }),
                encoding="utf-8",
            )
            py_res = resolve_graph_node(py_root, case["query"], include_docs=False, generation_override=gen)
            php_case = php_data["cases"][case["id"]]
            observations = [
                ResolutionObservation(
                    surface="python_graph",
                    found=bool(py_res.get("found")),
                    primary_id=(py_res.get("node") or {}).get("id"),
                    ambiguous=py_res.get("ambiguous"),
                    candidates=tuple(py_res.get("candidates") or ()),
                    related=tuple(py_res.get("related") or ()),
                ),
                ResolutionObservation(
                    surface="symfony_graph",
                    found=bool(php_case["graph"]["found"]),
                    primary_id=php_case["graph"]["primary"],
                    ambiguous=php_case["graph"]["ambiguous"],
                    candidates=tuple(php_case["graph"]["candidates"]),
                    related=tuple(php_case["graph"]["related"]),
                ),
                ResolutionObservation(
                    surface="intelligence_trace",
                    found=bool(php_case["trace"]["found"]),
                    primary_id=php_case["trace"]["primary"],
                    ambiguous=php_case["trace"]["ambiguous"],
                    candidates=tuple(php_case["trace"]["candidates"]),
                    related=tuple(php_case["trace"]["related"]),
                ),
            ]
            for obs in observations:
                with self.subTest(case=case["id"], surface=obs.surface):
                    evaluate_resolution_observation(case, obs).assert_passed()

        # Non-colliding single node reports ambiguous=False across PHP graph, PHP trace, and Python graph.
        graph_file.write_text(
            json.dumps({
                "schema_version": "1",
                "environment": "dev",
                "nodes": {
                    control["expected_id"]: {
                        "id": control["expected_id"],
                        "kind": control["kind"],
                        "name": control["query"],
                    }
                },
                "edges": [],
                "graph_complete": True,
                "incomplete_files": [],
                "dynamic_edges": [],
                "sources": {"container": True},
            }),
            encoding="utf-8",
        )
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
            (docs_app / "docs" / f"{kind}.md").write_text(
                f"# Entry {idx:02d}\n\nRef `{bare_span}`.\n",
                encoding="utf-8",
            )

        targets_list = [target for target, _ in cases.values()]
        php_probe = r"""
require $argv[1] . '/vendor/autoload.php';
$root = $argv[2];
$targets = json_decode($argv[3], true, 32, JSON_THROW_ON_ERROR);
$docs = new Minspec\Symple\DocsIndex();
$perTarget = [];
foreach ($targets as $target) {
    $perTarget[$target] = $docs->referencesForTargets($root, [$target]);
}
echo json_encode([
    'per_target' => $perTarget,
    'combined' => $docs->referencesForTargets($root, $targets, 200),
], JSON_THROW_ON_ERROR);
"""
        php_docs = _run_php_json(php_probe, str(docs_app), json.dumps(targets_list))

        for kind, (target, bare_span) in cases.items():
            py_hits = doc_references_for_targets(docs_app, [target])
            php_hits = php_docs["per_target"][target]
            expected_file = f"docs/{kind}.md"
            with self.subTest(kind=kind, target=target, bare_span=bare_span):
                self.assertEqual(php_hits, py_hits, f"PHP and Python doc references diverged for {target}")
                matching = [h for h in py_hits if h["file"] == expected_file]
                self.assertEqual(
                    1,
                    len(matching),
                    f"Expected bare code span `{bare_span}` in {expected_file} to match {target}",
                )
                self.assertIn(target, matching[0]["matched_targets"])
                self.assertIn("code_span", matching[0]["match_kinds"])

        py_combined = doc_references_for_targets(docs_app, targets_list, limit=200)
        self.assertEqual(php_docs["combined"], py_combined)

    def test_diagnostics_epistemic_honesty_with_observation_and_publication_versions(self):
        DiagnosticsObservation = _get_diagnostics_observation_cls()

        (self.root / "composer.json").write_text("{}\n", encoding="utf-8")
        (self.root / "src").mkdir(parents=True, exist_ok=True)
        (self.root / "src/Sample.php").write_text(
            "<?php\ndeclare(strict_types=1);\nfunction ok(): int { return 1; }\n",
            encoding="utf-8",
        )
        sf_unused = SymfonyDiagnosticsProvider(binary="/nonexistent/symfony-lsp")

        # 1. Complete confirmed publication (published_version == document_version == 3) -> complete=True, state="ready".
        complete_report = compose_file_diagnostics(
            self.root,
            "src/Sample.php",
            mago_supplier=lambda _: DiagnosticsObservation(
                diagnostics=(),
                completeness="complete",
                document_version=3,
                published_version=3,
            ),
            symfony_provider=sf_unused,
            trust_project_code=True,
            require_complete=True,
        )
        self.assertTrue(complete_report.complete)
        by_provider = {p.provider: p for p in complete_report.providers}
        self.assertEqual("ready", by_provider["mago"].state)
        self.assertTrue(by_provider["mago"].complete)
        self.assertEqual((), complete_report.diagnostics)

        # 2. Missing / unconfirmed / stale publications MUST report complete=False, state="unknown" and raise when require_complete=True!
        unconfirmed_cases = [
            (
                "published_version_none",
                lambda _: DiagnosticsObservation(
                    diagnostics=(),
                    completeness="complete",
                    document_version=3,
                    published_version=None,
                ),
            ),
            (
                "completeness_unknown",
                lambda _: DiagnosticsObservation(
                    diagnostics=(),
                    completeness="unknown",
                    document_version=3,
                    published_version=3,
                ),
            ),
            (
                "supplier_returns_none",
                lambda _: None,
            ),
            (
                "stale_publication_version",
                lambda _: DiagnosticsObservation(
                    diagnostics=(),
                    completeness="complete",
                    document_version=4,
                    published_version=3,
                ),
            ),
        ]

        for label, supplier in unconfirmed_cases:
            with self.subTest(case=label):
                with self.assertRaises(IncompleteAnalysisError):
                    compose_file_diagnostics(
                        self.root,
                        "src/Sample.php",
                        mago_supplier=supplier,
                        symfony_provider=sf_unused,
                        trust_project_code=True,
                        require_complete=True,
                    )

                partial = compose_file_diagnostics(
                    self.root,
                    "src/Sample.php",
                    mago_supplier=supplier,
                    symfony_provider=sf_unused,
                    trust_project_code=True,
                    require_complete=False,
                )
                self.assertFalse(partial.complete)
                mago_status = {p.provider: p for p in partial.providers}["mago"]
                self.assertFalse(mago_status.complete)
                self.assertEqual("unknown", mago_status.state)

        # 3. Stale observation carrying existing findings preserves those findings while marking complete=False/unknown.
        stale_diag = Diagnostic(
            path="src/Sample.php",
            range=Range(Position(2, 0), Position(2, 10)),
            severity=2,
            code="unused-variable",
            source="mago",
            message="Stale warning",
        )
        stale_with_diag = compose_file_diagnostics(
            self.root,
            "src/Sample.php",
            mago_supplier=lambda _: DiagnosticsObservation(
                diagnostics=(stale_diag,),
                completeness="complete",
                document_version=4,
                published_version=3,
            ),
            symfony_provider=sf_unused,
            trust_project_code=True,
            require_complete=False,
        )
        self.assertFalse(stale_with_diag.complete)
        self.assertEqual("unknown", {p.provider: p for p in stale_with_diag.providers}["mago"].state)
        self.assertEqual((stale_diag,), stale_with_diag.diagnostics)

    def test_intelligence_overlay_drift_calibrate_trust_validation_and_delegation(self):
        for fn_name in ("intel_overlay", "intel_drift", "intel_calibrate"):
            self.assertTrue(
                hasattr(intel_mod, fn_name),
                f"symple_php_domain.intelligence must export {fn_name}.",
            )

        intel_overlay = getattr(intel_mod, "intel_overlay")
        intel_drift = getattr(intel_mod, "intel_drift")
        intel_calibrate = getattr(intel_mod, "intel_calibrate")

        # 1. Trust boundary enforced BEFORE touching subprocess for all 3 functions.
        with patch("symple_php_domain.intelligence.subprocess.run") as run_mock:
            for fn in (intel_overlay, intel_drift, intel_calibrate):
                with self.assertRaises(RuntimeError) as ctx:
                    fn(self.root, trust_project_code=False)
                self.assertIn("--trust-project-code", str(ctx.exception))
            run_mock.assert_not_called()

        # 2. Input validation on buffers fails fast before invoking subprocess.
        with patch("symple_php_domain.intelligence.subprocess.run") as run_mock:
            for bad_buffers in (
                ["not-a-dict"],
                {"../escape.php": "<?php"},
                {"/abs/path.php": "<?php"},
                {"src/Ok.php": 123},
                {"": "<?php"},
            ):
                with self.subTest(bad_buffers=bad_buffers):
                    with self.assertRaises(ValueError):
                        intel_overlay(self.root, buffers=bad_buffers, trust_project_code=True)
                    with self.assertRaises(ValueError):
                        intel_drift(self.root, buffers=bad_buffers, trust_project_code=True)
            run_mock.assert_not_called()

        # 3. Subprocess delegation passes exact CLI args and returns structured data payloads.
        fake_bin = self.root / "bin/symple"
        fake_bin.parent.mkdir(parents=True, exist_ok=True)
        fake_bin.write_text("#!/usr/bin/env php\n", encoding="utf-8")

        buffers = {"src/Controller/OrderController.php": "<?php\n// edited buffer\n"}

        overlay_envelope = {
            "operation": "intel",
            "status": "completed",
            "summary": "Overlay computed.",
            "data": {"action": "overlay", "planes": ["buffer", "disk"], "findings": []},
        }
        with patch(
            "symple_php_domain.intelligence.subprocess.run",
            return_value=subprocess.CompletedProcess(["php"], 0, json.dumps(overlay_envelope), ""),
        ) as run_mock:
            res = intel_overlay(
                self.root,
                buffers=buffers,
                trust_project_code=True,
                php_binary="/usr/bin/php",
            )
        self.assertEqual("overlay", res["action"])
        cmd = run_mock.call_args.args[0]
        self.assertIn("intel", cmd)
        self.assertIn("overlay", cmd)
        buffer_flags = [arg for arg in cmd if arg.startswith("--buffers=")]
        self.assertEqual(1, len(buffer_flags))
        self.assertEqual(buffers, json.loads(buffer_flags[0].split("=", 1)[1]))

        drift_envelope = {
            "operation": "intel",
            "status": "completed",
            "summary": "Drift computed.",
            "data": {"action": "drift", "findings": [{"category": "plane_drift"}]},
        }
        with patch(
            "symple_php_domain.intelligence.subprocess.run",
            return_value=subprocess.CompletedProcess(["php"], 0, json.dumps(drift_envelope), ""),
        ) as run_mock:
            drift_res = intel_drift(
                self.root,
                buffers=buffers,
                trust_project_code=True,
                php_binary="/usr/bin/php",
            )
        self.assertEqual("drift", drift_res["action"])
        drift_cmd = run_mock.call_args.args[0]
        self.assertIn("drift", drift_cmd)
        self.assertTrue(any(arg.startswith("--buffers=") for arg in drift_cmd))

        cal_envelope = {
            "operation": "intel",
            "status": "completed",
            "summary": "Calibration complete.",
            "data": {"action": "calibrate", "results": {"security": {"calibrated": True}}},
        }
        with patch(
            "symple_php_domain.intelligence.subprocess.run",
            return_value=subprocess.CompletedProcess(["php"], 0, json.dumps(cal_envelope), ""),
        ) as run_mock:
            cal_res = intel_calibrate(
                self.root,
                trust_project_code=True,
                php_binary="/usr/bin/php",
            )
        self.assertEqual("calibrate", cal_res["action"])
        cal_cmd = run_mock.call_args.args[0]
        self.assertIn("intel", cal_cmd)
        self.assertIn("calibrate", cal_cmd)


if __name__ == "__main__":
    unittest.main()
