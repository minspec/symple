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
DOMAIN_SRC = REPO_ROOT / "resources/mago/serena/domain/src"
if str(DOMAIN_SRC) not in sys.path:
    sys.path.insert(0, str(DOMAIN_SRC))

import symple_php_domain.diagnostics as diagnostics_mod
import symple_php_domain.graph as graph_mod
import symple_php_domain.intelligence as intel_mod
import symple_php_domain.models as models_mod
from symple_php_domain.diagnostics import compose_file_diagnostics
from symple_php_domain.docs import doc_references_for_targets
from symple_php_domain.graph import VALID_KINDS, resolve_graph_node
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
        php_probe = r"""
require $argv[1] . '/vendor/autoload.php';

use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\SymfonyGraph;
use Minspec\Symple\SymfonyPreparation;

$appRoot = $argv[2];
$ref = new ReflectionClass(SymfonyGraph::class);
$priority = $ref->getConstant('KIND_PRIORITY');
$validKinds = SymfonyGraph::VALID_KINDS;

$files = [
    'composer.json' => json_encode(['name' => 'acme/py-php-parity'], JSON_THROW_ON_ERROR) . "\n",
    'composer.lock' => "{}\n",
    'bin/console' => "#!/usr/bin/env php\n<?php\n",
    'mago.toml' => "extends = [\".symple/mago/config.toml\"]\n",
    'vendor/autoload.php' => "<?php\n",
    'vendor/carthage-software/mago/composer/src/Sdk/Worker.php' => "<?php\n",
    'vendor/byte-kitsune/mago-symfony-wiring/src/Extension.php' => "<?php\n",
    'vendor/byte-kitsune/mago-symfony-wiring/bin/create-container-reference.php' => "<?php\n",
    'vendor/composer/installed.json' => json_encode([
        'packages' => [
            ['name' => 'carthage-software/mago', 'version' => '1.61.0'],
            ['name' => 'byte-kitsune/mago-symfony-wiring', 'version' => '1.3.1'],
        ],
    ], JSON_THROW_ON_ERROR) . "\n",
];
foreach ($files as $rel => $content) {
    $abs = $appRoot . '/' . $rel;
    if (!is_dir(dirname($abs))) {
        mkdir(dirname($abs), 0777, true);
    }
    file_put_contents($abs, $content);
}
foreach (SymfonyPreparation::configurationFiles() as $rel => $content) {
    $abs = $appRoot . '/' . $rel;
    if (!is_dir(dirname($abs))) {
        mkdir(dirname($abs), 0777, true);
    }
    file_put_contents($abs, $content);
}
$paths = PreparationSnapshot::pathsFor();
file_put_contents($appRoot . '/' . $paths['config'], PreparationSnapshot::activeConfig());
$referenceBytes = json_encode([
    'schema_version' => '3',
    'environment' => 'dev',
    'scope' => 'compiled_container_autowiring',
    'definitions' => [],
    'aliases' => [],
], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
file_put_contents($appRoot . '/' . $paths['reference'], $referenceBytes);
$referenceSha = hash('sha256', $referenceBytes);
$inputsSnapshot = (new PreparationSnapshot())->snapshot($appRoot, 'vendor');

$writeGraph = static function (array $nodes) use ($appRoot, $paths, $referenceSha, $inputsSnapshot): void {
    $graphBytes = PreparationSnapshot::json([
        'schema_version' => '1',
        'environment' => 'dev',
        'nodes' => $nodes,
        'edges' => [],
        'graph_complete' => true,
        'incomplete_files' => [],
        'dynamic_edges' => [],
        'sources' => ['container' => true],
    ]);
    file_put_contents($appRoot . '/' . $paths['graph'], $graphBytes);
    file_put_contents($appRoot . '/' . $paths['manifest'], PreparationSnapshot::json([
        'schema' => 1,
        'state' => 'ready',
        'enabled' => true,
        'preparation_id' => str_repeat('a', 32),
        'prepared_at' => '2026-12-19T00:00:00+00:00',
        'environment' => 'dev',
        'debug' => true,
        'vendor_directory' => 'vendor',
        'php_version' => PHP_VERSION,
        'dependencies' => SymfonyPreparation::REQUIREMENTS,
        'reference_sha256' => $referenceSha,
        'graph_sha256' => hash('sha256', $graphBytes),
        'inputs_sha256' => $inputsSnapshot['sha256'],
        'input_files' => $inputsSnapshot['files'],
    ]));
};

$graph = new SymfonyGraph();
$sortedKinds = $validKinds;
sort($sortedKinds, SORT_STRING);
$pairs = [];
$count = count($sortedKinds);
for ($i = 0; $i < $count; ++$i) {
    for ($j = $i + 1; $j < $count; ++$j) {
        $ka = $sortedKinds[$i];
        $kb = $sortedKinds[$j];
        $idA = $ka . ':shared_target';
        $idB = $kb . ':shared_target';
        // Reverse insertion order [B, A] so priority must actually sort rather than preserve input order.
        $writeGraph([
            $idB => ['id' => $idB, 'kind' => $kb, 'name' => 'shared_target'],
            $idA => ['id' => $idA, 'kind' => $ka, 'name' => 'shared_target'],
        ]);
        $res = $graph->query($appRoot, action: 'node', query: 'shared_target', includeDocs: false);
        $pairs[$ka . '|' . $kb] = [
            'found' => $res['found'] ?? false,
            'primary' => $res['node']['id'] ?? null,
            'ambiguous' => $res['ambiguous'] ?? null,
            'candidates' => $res['candidates'] ?? null,
            'related' => $res['related'] ?? null,
        ];
    }
}

$writeGraph([
    'route:only_route' => ['id' => 'route:only_route', 'kind' => 'route', 'name' => 'only_route'],
]);
$single = $graph->query($appRoot, action: 'node', query: 'only_route', includeDocs: false);

echo json_encode([
    'valid_kinds' => $validKinds,
    'kind_priority' => $priority,
    'pairs' => $pairs,
    'single_ambiguous' => $single['ambiguous'] ?? null,
], JSON_THROW_ON_ERROR);
"""
        php_root = self.root / "php_app"
        php_root.mkdir(parents=True)
        php_data = _run_php_json(php_probe, str(php_root))

        # 1. Exact kind list and priority map parity between PHP and Python.
        self.assertEqual(20, len(VALID_KINDS))
        self.assertEqual(set(php_data["valid_kinds"]), set(VALID_KINDS))
        self.assertEqual(
            php_data["kind_priority"],
            dict(graph_mod._KIND_PRIORITY),
            "PHP SymfonyGraph::KIND_PRIORITY and Python symple_php_domain.graph._KIND_PRIORITY must be identical.",
        )

        # 2. All 190 pairs must agree 100% on primary node, ambiguous=True, candidates, and related.
        py_root = self.root / "py_app"
        graph_dir = py_root / ".symple/mago"
        graph_dir.mkdir(parents=True)
        graph_file = graph_dir / "symfony-graph.dev.json"
        gen = "d" * 64

        sorted_kinds = sorted(VALID_KINDS)
        all_pairs = list(combinations(sorted_kinds, 2))
        self.assertEqual(190, len(all_pairs))

        for kind_a, kind_b in all_pairs:
            key = f"{kind_a}|{kind_b}"
            php_pair = php_data["pairs"][key]
            id_a = f"{kind_a}:shared_target"
            id_b = f"{kind_b}:shared_target"

            # Reverse insertion order [B, A] in Python too.
            graph_file.write_text(
                json.dumps(
                    {
                        "schema_version": "1",
                        "environment": "dev",
                        "nodes": {
                            id_b: {"id": id_b, "kind": kind_b, "name": "shared_target"},
                            id_a: {"id": id_a, "kind": kind_a, "name": "shared_target"},
                        },
                        "edges": [],
                        "graph_complete": True,
                        "incomplete_files": [],
                        "dynamic_edges": [],
                        "sources": {"container": True},
                    }
                ),
                encoding="utf-8",
            )
            py_res = resolve_graph_node(
                py_root, "shared_target", include_docs=False, generation_override=gen
            )

            with self.subTest(pair=key):
                self.assertTrue(php_pair["found"])
                self.assertTrue(py_res["found"])
                self.assertTrue(
                    php_pair["ambiguous"], f"PHP must report ambiguous=True for {key}"
                )
                self.assertTrue(
                    py_res.get("ambiguous"), f"Python must report ambiguous=True for {key}"
                )
                self.assertEqual(
                    php_pair["primary"],
                    py_res["node"]["id"],
                    f"PHP and Python chose different primary node for {key}",
                )
                self.assertEqual(
                    php_pair["candidates"],
                    py_res.get("candidates"),
                    f"PHP and Python candidates list diverged for {key}",
                )
                self.assertEqual(2, len(py_res["candidates"]))
                self.assertEqual(py_res["node"]["id"], py_res["candidates"][0])
                self.assertEqual(php_pair["related"], py_res["related"])

        # Non-colliding single node reports ambiguous=False on both sides.
        graph_file.write_text(
            json.dumps(
                {
                    "schema_version": "1",
                    "environment": "dev",
                    "nodes": {
                        "route:only_route": {
                            "id": "route:only_route",
                            "kind": "route",
                            "name": "only_route",
                        }
                    },
                    "edges": [],
                    "graph_complete": True,
                    "incomplete_files": [],
                    "dynamic_edges": [],
                    "sources": {"container": True},
                }
            ),
            encoding="utf-8",
        )
        py_single = resolve_graph_node(
            py_root, "only_route", include_docs=False, generation_override=gen
        )
        self.assertIs(False, php_data["single_ambiguous"])
        self.assertIs(False, py_single.get("ambiguous"))

    def test_cross_language_20_kind_docs_expansion_parity(self):
        cases = {
            "service": ("service:App\\Billing\\PaymentGateway", "PaymentGateway"),
            "symbol": ("symbol:App\\Order\\OrderController::checkout", "OrderController::checkout"),
            "route": ("route:order_checkout", "order_checkout"),
            "template": ("template:order/checkout.html.twig", "order/checkout.html.twig"),
            "event": ("event:App\\Event\\OrderSubmittedEvent", "OrderSubmittedEvent"),
            "command": ("command:app:reconcile-orders", "app:reconcile-orders"),
            "message": ("message:App\\Message\\DispatchShipment", "DispatchShipment"),
            "attribute": ("attribute:App\\Security\\Attribute\\RequireTenant", "RequireTenant"),
            "entity": ("entity:App\\Entity\\InvoiceRecord", "InvoiceRecord"),
            "permission": ("permission:ROLE_BILLING_AUDITOR", "ROLE_BILLING_AUDITOR"),
            "form": ("form:App\\Form\\CheckoutAddressType", "CheckoutAddressType"),
            "component": ("component:OrderSummaryCard", "OrderSummaryCard"),
            "config": ("config:config/packages/messenger.yaml#framework.messenger", "framework.messenger"),
            "parameter": ("parameter:app.billing_currency", "app.billing_currency"),
            "translation": ("translation:messages:checkout.submit", "checkout.submit"),
            "stimulus": ("stimulus:checkout", "checkout"),
            "workflow": ("workflow:order_lifecycle", "order_lifecycle"),
            "firewall": ("firewall:main", "main"),
            "env_var": ("env_var:STRIPE_KEY", "STRIPE_KEY"),
            "test": ("test:App\\Tests\\OrderCheckoutTest", "OrderCheckoutTest"),
        }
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
            with self.assertRaisesRegex(RuntimeError, "--trust-project-code"):
                intel_overlay(self.root, trust_project_code=False)
            with self.assertRaisesRegex(RuntimeError, "--trust-project-code"):
                intel_drift(self.root, trust_project_code=False)
            with self.assertRaisesRegex(RuntimeError, "--trust-project-code"):
                intel_calibrate(self.root, trust_project_code=False)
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
