#!/usr/bin/env python3
"""Automated AST and workflow bloat, zero-regex, and boundary policy checker."""
from __future__ import annotations

from dataclasses import asdict, dataclass
import json
from pathlib import Path
import sys
from typing import Any

ROOT = Path(__file__).resolve().parents[2]
DEV_DIR = ROOT / "dev"
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))

from conf_graph import load_config_graph  # noqa: E402
from testkit.inventory import collect_inventory, inspect_php_files, inspect_python_file  # noqa: E402


@dataclass(frozen=True)
class Violation:
    rule: str
    path: str
    message: str


def _expand_php_roots(repo: Path, roots: list[str]) -> list[str]:
    paths: list[str] = []
    for entry in roots:
        target = repo / entry
        if target.is_file():
            paths.append(entry)
        elif target.is_dir():
            for p in sorted(target.rglob("*.php")):
                if "vendor" not in p.parts:
                    paths.append(p.relative_to(repo).as_posix())
    return sorted(set(paths))


def _expand_py_roots(repo: Path, roots: list[str]) -> list[str]:
    paths: list[str] = []
    for entry in roots:
        target = repo / entry
        if target.is_file():
            paths.append(entry)
        elif target.is_dir():
            for p in sorted(target.rglob("*.py")):
                if "__pycache__" not in p.parts and "vendor" not in p.parts:
                    paths.append(p.relative_to(repo).as_posix())
    return sorted(set(paths))


def _matches_prefix_or_exact(path: str, allowed: list[str]) -> bool:
    for rule in allowed:
        if rule.endswith("/") and path.startswith(rule):
            return True
        if path == rule:
            return True
    return False


def check_policy(repo: Path = ROOT) -> tuple[list[Violation], dict[str, Any]]:
    violations: list[Violation] = []
    graph = load_config_graph(repo)
    graph_errors = graph.validate()
    for err in graph_errors:
        violations.append(Violation("conf_graph", "dev/conf/index.yml", err))

    policy = graph.data("conf.tests.policy")
    lanes = graph.data("conf.ci.lanes")
    budgets = policy["budgets"]
    inv = collect_inventory(repo)

    # 1. Zero-regex Python AST enforcement across tests/, dev/, tools/.
    for py_path in _expand_py_roots(repo, list(policy["zero_regex_python_roots"])):
        info = inspect_python_file(repo, py_path)
        for usage in info["re_usages"]:
            violations.append(
                Violation("zero_regex_python", py_path, f"Line {usage['line']}: forbidden regex import ({usage['name']}); use AST/YAML/token parsers.")
            )

    # 2. Zero-regex PHP AST enforcement across tests/, tools/, and semantic src/ engines.
    for info in inspect_php_files(repo, _expand_php_roots(repo, list(policy["zero_regex_php_roots"]))):
        for call in info["preg_calls"]:
            violations.append(
                Violation("zero_regex_php", info["path"], f"Line {call['line']}: forbidden {call['function']}() call; use AST/token parsers.")
            )

    # 3. Independent PHP test support import boundary.
    forbidden_imports = set(policy["forbidden_php_support_imports"])
    independent_support = set(policy["independent_php_support"])
    for entry in inv["php"]:
        if entry["path"] in independent_support:
            leaked = sorted(forbidden_imports & set(entry["imports"]))
            if leaked:
                violations.append(
                    Violation("support_boundary", entry["path"], f"Independent support file imports production analyzers: {', '.join(leaked)}")
                )

    # 4. File size & per-test assertion budgets + forbidden manual manifest.json construction.
    max_php_loc = int(budgets["max_php_test_file_lines"])
    max_py_loc = int(budgets["max_py_test_file_lines"])
    max_asserts = int(budgets["max_static_asserts_per_test_method"])
    allowed_manifest = list(budgets["forbid_manual_manifest_json_outside"])

    for entry in inv["php"]:
        if entry["role"] == "test" and entry["lines"] > max_php_loc:
            violations.append(Violation("max_php_test_file_lines", entry["path"], f"{entry['lines']} lines exceeds budget of {max_php_loc}."))
        for method, meta in entry["test_methods"].items():
            if meta["static_asserts"] > max_asserts:
                violations.append(
                    Violation("max_static_asserts", entry["path"], f"{method}() has {meta['static_asserts']} static assertions (budget {max_asserts}).")
                )
        if entry["manual_manifest_literals"] and not _matches_prefix_or_exact(entry["path"], allowed_manifest):
            violations.append(
                Violation("manual_manifest_fixture", entry["path"], "Use PreparedWorkspaceFixture instead of hand-writing manifest.json.")
            )

    for entry in inv["python"]:
        if entry["role"] == "test" and entry["lines"] > max_py_loc:
            violations.append(Violation("max_py_test_file_lines", entry["path"], f"{entry['lines']} lines exceeds budget of {max_py_loc}."))
        for method, meta in entry["test_methods"].items():
            if meta["static_asserts"] > max_asserts:
                violations.append(
                    Violation("max_static_asserts", entry["path"], f"{method}() has {meta['static_asserts']} static assertions (budget {max_asserts}).")
                )

    # 5. CI workflow slot budgets and provider trigger synchronization.
    workflows = inv["workflows"]
    if len(workflows) > int(budgets["max_workflows"]):
        violations.append(
            Violation("max_workflows", ".github/workflows", f"{len(workflows)} workflows exceeds budget of {budgets['max_workflows']}.")
        )
    slot_limits = budgets.get("max_ci_runner_slots_per_workflow", {})
    php_slot_limits = budgets.get("max_setup_php_slots_per_workflow", {})
    wf_by_path = {w["path"]: w for w in workflows}

    for wf_path, limit in slot_limits.items():
        if wf_path in wf_by_path and wf_by_path[wf_path]["runner_slots"] > int(limit):
            violations.append(
                Violation("max_ci_runner_slots", wf_path, f"{wf_by_path[wf_path]['runner_slots']} runner slots exceeds budget of {limit}.")
            )
    for wf_path, limit in php_slot_limits.items():
        if wf_path in wf_by_path and wf_by_path[wf_path]["setup_php_slots"] > int(limit):
            violations.append(
                Violation("max_setup_php_slots", wf_path, f"{wf_by_path[wf_path]['setup_php_slots']} setup-php slots exceeds budget of {limit}.")
            )

    mago_wf = wf_by_path.get(".github/workflows/mago-providers.yml")
    expected_provider_paths = list(lanes["provider_trigger_paths"])
    if mago_wf is not None and mago_wf["pr_paths"] != expected_provider_paths:
        violations.append(
            Violation(
                "provider_trigger_sync",
                ".github/workflows/mago-providers.yml",
                "on.pull_request.paths does not match dev/conf/ci/lanes.yml#provider_trigger_paths.",
            )
        )

    # 6. Forbidden unneeded dev dependencies in root composer.json.
    composer = json.loads((repo / "composer.json").read_text(encoding="utf-8"))
    req_dev = composer.get("require-dev", {})
    for dep in budgets.get("forbid_unneeded_dev_dependencies", []):
        if dep in req_dev:
            violations.append(
                Violation("unneeded_dev_dependency", "composer.json", f"require-dev must not reintroduce redundant dependency {dep!r}.")
            )

    return violations, inv["summary"]


def main(argv: list[str] | None = None) -> int:
    as_json = bool(argv and "--json" in argv)
    violations, summary = check_policy(ROOT)
    if as_json:
        print(json.dumps({"ok": not violations, "violations": [asdict(v) for v in violations], "summary": summary}, indent=2))
    elif violations:
        for v in violations:
            print(f"FAIL [{v.rule}] {v.path}: {v.message}", file=sys.stderr)
    else:
        print(
            f"bloat-check OK: {summary['total_surface_loc']} LOC, {summary['workflow_files']} workflows "
            f"({summary['ci_runner_slots']} runner slots, {summary['ci_setup_php_slots']} setup-php), zero regex violations."
        )
    return 1 if violations else 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
