"""AST-based architectural boundary and zero-regex policy guards."""
from __future__ import annotations

import ast
from pathlib import Path
import sys
import unittest

REPO_ROOT = Path(__file__).resolve().parents[2]
DEV_DIR = REPO_ROOT / "dev"
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))


FORBIDDEN_CONTRACT_IMPORTS = ("symple_php_domain", "testkit.adapters")
REGEX_ASSERTION_METHODS = frozenset({"assertRegex", "assertNotRegex", "assertRaisesRegex"})


def find_forbidden_imports(source: str, forbidden_prefixes: tuple[str, ...]) -> list[tuple[int, str]]:
    """Inspect a Python module AST and return any forbidden import `(line, module)`."""
    tree = ast.parse(source)
    violations: list[tuple[int, str]] = []
    for node in ast.walk(tree):
        if isinstance(node, ast.Import):
            for alias in node.names:
                if any(alias.name == p or alias.name.startswith(p + ".") for p in forbidden_prefixes):
                    violations.append((node.lineno, alias.name))
        elif isinstance(node, ast.ImportFrom):
            mod = node.module or ""
            if any(mod == p or mod.startswith(p + ".") for p in forbidden_prefixes):
                violations.append((node.lineno, mod))
    return violations


def find_regex_usages(source: str) -> list[tuple[int, str]]:
    """Inspect a Python module AST and return any `re` import or regex test assertion."""
    tree = ast.parse(source)
    hits: list[tuple[int, str]] = []
    for node in ast.walk(tree):
        if isinstance(node, ast.Import):
            for alias in node.names:
                if alias.name == "re":
                    hits.append((node.lineno, "import re"))
        elif isinstance(node, ast.ImportFrom) and node.module == "re":
            hits.append((node.lineno, "from re import ..."))
        elif isinstance(node, ast.Attribute) and node.attr in REGEX_ASSERTION_METHODS:
            hits.append((node.lineno, node.attr))
    return hits


class ArchitectureBoundaryTest(unittest.TestCase):
    def test_contracts_do_not_import_production_resolvers(self):
        protected_modules = (
            REPO_ROOT / "dev/conf_graph.py",
            REPO_ROOT / "dev/testkit/ports.py",
            REPO_ROOT / "dev/testkit/contracts.py",
            REPO_ROOT / "dev/testkit/calibration.py",
        )
        for path in protected_modules:
            with self.subTest(module=path.relative_to(REPO_ROOT).as_posix()):
                violations = find_forbidden_imports(path.read_text(encoding="utf-8"), FORBIDDEN_CONTRACT_IMPORTS)
                self.assertEqual(
                    [],
                    violations,
                    f"Independent test-kit module {path.name} must not depend on production resolvers or concrete adapters.",
                )

        # Self-test: prove an accidental import of a production resolver is caught, while a new adapter is welcomed!
        bad_contract = "from symple_php_domain.graph import resolve_graph_node\n"
        self.assertEqual([(1, "symple_php_domain.graph")], find_forbidden_imports(bad_contract, FORBIDDEN_CONTRACT_IMPORTS))

        good_adapter = "from testkit.ports import BindingObservation\nclass CustomAdapter:\n    name = 'custom'\n"
        self.assertEqual([], find_forbidden_imports(good_adapter, FORBIDDEN_CONTRACT_IMPORTS))

    def test_migrated_config_tools_and_tests_contain_zero_regex(self):
        checked_roots = (REPO_ROOT / "tests", REPO_ROOT / "dev", REPO_ROOT / "tools")
        violations: list[str] = []
        for base in checked_roots:
            for path in sorted(base.rglob("*.py")):
                rel_parts = path.relative_to(REPO_ROOT).parts
                if any(part in ("vendor", "var", "node_modules", "__pycache__") for part in rel_parts):
                    continue
                hits = find_regex_usages(path.read_text(encoding="utf-8"))
                if hits:
                    rel = path.relative_to(REPO_ROOT).as_posix()
                    violations.append(f"{rel}: {hits}")
        self.assertEqual([], violations, "Regex usage found in tests/dev/tools Python files:\n" + "\n".join(violations))


if __name__ == "__main__":
    unittest.main()
