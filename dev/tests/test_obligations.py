"""Independent behavioral obligation discovery and coverage verification."""
from __future__ import annotations

import ast
from pathlib import Path
import sys
import unittest

REPO_ROOT = Path(__file__).resolve().parents[2]
DEV_DIR = REPO_ROOT / "dev"
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))

from conf_graph import load_config_graph  # noqa: E402


def discover_python_test_method(repo_root: Path, spec: str) -> str | None:
    """Verify `<rel_path>::<ClassName>::<method_name>` exists via Python AST; returns error or None."""
    parts = spec.split("::")
    if len(parts) != 3:
        return f"Malformed Python test target (expected file::Class::method): {spec!r}"
    rel_path, class_name, method_name = parts
    target_file = repo_root / rel_path
    if not target_file.is_file():
        return f"Missing Python test file {rel_path!r} for target {spec!r}"
    tree = ast.parse(target_file.read_text(encoding="utf-8"))
    for node in tree.body:
        if isinstance(node, ast.ClassDef) and node.name == class_name:
            methods = {
                item.name
                for item in node.body
                if isinstance(item, (ast.FunctionDef, ast.AsyncFunctionDef))
            }
            if method_name in methods:
                return None
            return f"Missing method {method_name!r} on class {class_name!r} in {rel_path!r}"
    return f"Missing class {class_name!r} in {rel_path!r}"


class ObligationDiscoveryTest(unittest.TestCase):
    def test_every_declared_obligation_and_fault_witness_is_discoverable(self):
        graph = load_config_graph(REPO_ROOT)
        self.assertEqual([], graph.validate())

        known_lanes = set(graph.ref("conf.ci.lanes#lanes").keys())
        obligations = graph.ref("conf.tests.obligations#obligations")
        self.assertGreaterEqual(len(obligations), 10)

        obligation_ids: set[str] = set()
        errors: list[str] = []
        for entry in obligations:
            oid = str(entry["id"])
            if oid in obligation_ids:
                errors.append(f"Duplicate obligation id: {oid}")
            obligation_ids.add(oid)

            contract_ref = str(entry["contract_ref"])
            if contract_ref not in graph.nodes:
                errors.append(f"Obligation {oid} references unknown config node {contract_ref!r}")

            if not entry.get("adapters"):
                errors.append(f"Obligation {oid} declares no adapters")

            php_tests = list(entry.get("php_tests") or [])
            py_tests = list(entry.get("python_tests") or [])
            if not php_tests and not py_tests:
                errors.append(f"Obligation {oid} has zero PHP and zero Python tests")

            for lane in entry.get("ci_lanes") or []:
                if lane not in known_lanes:
                    errors.append(f"Obligation {oid} references unknown CI lane {lane!r}")

            for py_target in py_tests:
                err = discover_python_test_method(REPO_ROOT, str(py_target))
                if err is not None:
                    errors.append(f"Obligation {oid}: {err}")

        # Verify every declared fault witness maps to a known obligation.
        for witness in graph.ref("conf.contracts.calibration#fault_witnesses"):
            guarantee = str(witness["guarantee"])
            if guarantee not in obligation_ids:
                errors.append(f"Fault witness {witness['id']!r} maps to unknown obligation {guarantee!r}")

        self.assertEqual([], errors, "Obligation discovery failures:\n" + "\n".join(errors))

    def test_missing_or_renamed_obligation_test_is_detected(self):
        err = discover_python_test_method(
            REPO_ROOT,
            "dev/tests/test_config_graph.py::ConfigGraphIntegrityTest::test_deleted_obligation",
        )
        self.assertIsNotNone(err)
        self.assertIn("Missing method 'test_deleted_obligation'", err)


if __name__ == "__main__":
    unittest.main()
