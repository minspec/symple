#!/usr/bin/env python3
"""Automated zero-regex AST and CI workflow inventory for minspec/symple."""
from __future__ import annotations

import ast
import json
from pathlib import Path
import subprocess
import sys
from typing import Any

ROOT = Path(__file__).resolve().parents[2]
DEV_DIR = ROOT / "dev"
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))

from conf_graph import load_yaml  # noqa: E402

_PHP_INSPECT_SCRIPT = r"""
require $argv[1] . '/vendor/autoload.php';
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

$parser = (new ParserFactory())->createForNewestSupportedVersion();
$files = json_decode(file_get_contents('php://stdin'), true, 512, JSON_THROW_ON_ERROR);
$out = [];
foreach ($files as $rel) {
    $abs = $argv[1] . '/' . $rel;
    $code = (string) file_get_contents($abs);
    $lines = substr_count($code, "\n") + ($code !== '' && !str_ends_with($code, "\n") ? 1 : 0);
    $ast = $parser->parse($code) ?? [];
    $info = [
        'path' => $rel,
        'lines' => $lines,
        'classes' => [],
        'imports' => [],
        'test_methods' => [],
        'preg_calls' => [],
        'manual_manifest_literals' => false,
    ];
    $visitor = new class ($info) extends NodeVisitorAbstract {
        private ?string $currentTest = null;
        public function __construct(public array &$info) {}
        public function enterNode(Node $node): null {
            if ($node instanceof Use_) {
                foreach ($node->uses as $use) {
                    $this->info['imports'][] = $use->name->toString();
                }
            } elseif ($node instanceof GroupUse) {
                $prefix = $node->prefix->toString();
                foreach ($node->uses as $use) {
                    $this->info['imports'][] = $prefix . '\\' . $use->name->toString();
                }
            } elseif ($node instanceof Class_ && $node->name !== null) {
                $this->info['classes'][] = $node->name->toString();
            } elseif ($node instanceof ClassMethod) {
                $name = $node->name->toString();
                $hasTestAttr = false;
                foreach ($node->attrGroups as $ag) {
                    foreach ($ag->attrs as $attr) {
                        if (str_ends_with($attr->name->toString(), 'Test')) {
                            $hasTestAttr = true;
                        }
                    }
                }
                if (str_starts_with($name, 'test') || $hasTestAttr) {
                    $this->currentTest = $name;
                    $this->info['test_methods'][$name] = ['line' => $node->getStartLine(), 'static_asserts' => 0];
                }
            } elseif ($node instanceof FuncCall && $node->name instanceof Name) {
                $fn = strtolower($node->name->toString());
                if (str_starts_with($fn, 'preg_')) {
                    $this->info['preg_calls'][] = ['function' => $fn, 'line' => $node->getStartLine()];
                }
            } elseif ($node instanceof String_) {
                if (str_contains($node->value, 'manifest.json')) {
                    $this->info['manual_manifest_literals'] = true;
                }
            } elseif ($this->currentTest !== null && ($node instanceof StaticCall || $node instanceof MethodCall) && $node->name instanceof Identifier) {
                if (str_starts_with($node->name->toString(), 'assert')) {
                    $this->info['test_methods'][$this->currentTest]['static_asserts']++;
                }
            }
            return null;
        }
        public function leaveNode(Node $node): null {
            if ($node instanceof ClassMethod && $this->currentTest === $node->name->toString()) {
                $this->currentTest = null;
            }
            return null;
        }
    };
    $traverser = new NodeTraverser();
    $traverser->addVisitor($visitor);
    $traverser->traverse($ast);
    $info['test_methods'] = (object) $info['test_methods'];
    $out[] = $info;
}
echo json_encode($out, JSON_THROW_ON_ERROR);
"""


def _tracked_files(repo: Path) -> list[str]:
    raw = subprocess.check_output(["git", "ls-files", "-z"], cwd=repo)
    return [part.decode("utf-8", errors="replace") for part in raw.split(b"\x00") if part]


def inspect_php_files(repo: Path, rel_paths: list[str]) -> list[dict[str, Any]]:
    if not rel_paths:
        return []
    php_bin = "php"
    if not (repo / "vendor/autoload.php").is_file():
        return [{"path": p, "lines": len((repo / p).read_text(encoding="utf-8").splitlines()), "classes": [], "imports": [], "test_methods": {}, "preg_calls": [], "manual_manifest_literals": False} for p in rel_paths]
    proc = subprocess.run(
        [php_bin, "-r", _PHP_INSPECT_SCRIPT, str(repo)],
        input=json.dumps(rel_paths),
        capture_output=True,
        text=True,
        check=True,
    )
    return json.loads(proc.stdout)


def inspect_python_file(repo: Path, rel_path: str) -> dict[str, Any]:
    text = (repo / rel_path).read_text(encoding="utf-8")
    lines = len(text.splitlines())
    tree = ast.parse(text, filename=rel_path)
    imports: list[str] = []
    re_usages: list[dict[str, Any]] = []
    test_methods: dict[str, dict[str, int]] = {}
    manual_manifest_literals = False

    class _Visitor(ast.NodeVisitor):
        def __init__(self) -> None:
            self.current_test: str | None = None

        def visit_Import(self, node: ast.Import) -> None:
            for alias in node.names:
                imports.append(alias.name)
                if alias.name == "re" or alias.name.startswith("re."):
                    re_usages.append({"kind": "import", "name": alias.name, "line": node.lineno})

        def visit_ImportFrom(self, node: ast.ImportFrom) -> None:
            mod = node.module or ""
            imports.append(mod)
            if mod == "re" or mod.startswith("re."):
                re_usages.append({"kind": "from_import", "name": mod, "line": node.lineno})

        def visit_FunctionDef(self, node: ast.FunctionDef) -> None:
            self._visit_fn(node)

        def visit_AsyncFunctionDef(self, node: ast.AsyncFunctionDef) -> None:
            self._visit_fn(node)

        def _visit_fn(self, node: ast.FunctionDef | ast.AsyncFunctionDef) -> None:
            prev = self.current_test
            if node.name.startswith("test_"):
                self.current_test = node.name
                test_methods[node.name] = {"line": node.lineno, "static_asserts": 0}
            self.generic_visit(node)
            self.current_test = prev

        def visit_Assert(self, node: ast.Assert) -> None:
            if self.current_test is not None:
                test_methods[self.current_test]["static_asserts"] += 1
            self.generic_visit(node)

        def visit_Call(self, node: ast.Call) -> None:
            if self.current_test is not None and isinstance(node.func, ast.Attribute) and node.func.attr.startswith("assert"):
                test_methods[self.current_test]["static_asserts"] += 1
            self.generic_visit(node)

        def visit_Constant(self, node: ast.Constant) -> None:
            nonlocal manual_manifest_literals
            if isinstance(node.value, str) and "manifest.json" in node.value:
                manual_manifest_literals = True

    _Visitor().visit(tree)
    return {
        "path": rel_path,
        "lines": lines,
        "imports": sorted(set(imports)),
        "test_methods": test_methods,
        "re_usages": re_usages,
        "manual_manifest_literals": manual_manifest_literals,
    }


def _matrix_multiplier(job: dict[str, Any]) -> int:
    strategy = job.get("strategy")
    if not isinstance(strategy, dict):
        return 1
    matrix = strategy.get("matrix")
    if not isinstance(matrix, dict):
        return 1
    dims = [len(v) for k, v in matrix.items() if k not in ("include", "exclude") and isinstance(v, list)]
    count = 1
    for d in dims:
        count *= max(d, 1)
    include = matrix.get("include")
    if isinstance(include, list) and not dims:
        count = len(include)
    exclude = matrix.get("exclude")
    if isinstance(exclude, list):
        count = max(1, count - len(exclude))
    return count


def inspect_workflows(repo: Path) -> list[dict[str, Any]]:
    wf_dir = repo / ".github/workflows"
    if not wf_dir.is_dir():
        return []
    workflows: list[dict[str, Any]] = []
    for path in sorted(wf_dir.glob("*.yml")):
        rel = path.relative_to(repo).as_posix()
        text = path.read_text(encoding="utf-8")
        doc = load_yaml(text)
        if not isinstance(doc, dict):
            continue
        raw_on = doc.get("on", doc.get(True, {}))
        triggers = sorted(raw_on.keys()) if isinstance(raw_on, dict) else ([raw_on] if isinstance(raw_on, str) else list(raw_on or []))
        pr_paths: list[str] | None = None
        if isinstance(raw_on, dict) and isinstance(raw_on.get("pull_request"), dict):
            paths_val = raw_on["pull_request"].get("paths")
            if isinstance(paths_val, list):
                pr_paths = [str(p) for p in paths_val]

        jobs_info: dict[str, Any] = {}
        total_slots = 0
        setup_php_slots = 0
        composer_install_steps = 0
        raw_jobs = doc.get("jobs") or {}
        if isinstance(raw_jobs, dict):
            for job_id, job in raw_jobs.items():
                if not isinstance(job, dict):
                    continue
                slots = _matrix_multiplier(job)
                steps = job.get("steps") or []
                has_setup_php = False
                job_composer = 0
                for step in steps:
                    if not isinstance(step, dict):
                        continue
                    uses = str(step.get("uses", ""))
                    run_cmd = str(step.get("run", ""))
                    if "setup-php" in uses:
                        has_setup_php = True
                    if "composer install" in run_cmd or "composer update" in run_cmd:
                        job_composer += 1
                total_slots += slots
                if has_setup_php:
                    setup_php_slots += slots
                composer_install_steps += job_composer * slots
                jobs_info[str(job_id)] = {
                    "name": str(job.get("name", job_id)),
                    "runs_on": job.get("runs-on"),
                    "slots": slots,
                    "needs": job.get("needs"),
                    "has_setup_php": has_setup_php,
                    "composer_install_steps": job_composer,
                }
        workflows.append({
            "path": rel,
            "lines": len(text.splitlines()),
            "triggers": triggers,
            "pr_paths": pr_paths,
            "jobs": jobs_info,
            "runner_slots": total_slots,
            "setup_php_slots": setup_php_slots,
            "composer_install_steps": composer_install_steps,
        })
    return workflows


def collect_inventory(repo: Path = ROOT) -> dict[str, Any]:
    tracked = _tracked_files(repo)
    # Include untracked files under tests/, dev/, tools/, .github/workflows/ so pre-commit inventory works live too.
    live_paths = set(tracked)
    for base in ("tests", "website/tests", "dev", "tools", ".github/workflows"):
        base_dir = repo / base
        if base_dir.is_dir():
            for p in base_dir.rglob("*"):
                if p.is_file() and "__pycache__" not in p.parts and "vendor" not in p.parts:
                    live_paths.add(p.relative_to(repo).as_posix())
    all_paths = sorted(p for p in live_paths if (repo / p).is_file())

    php_test_paths = [p for p in all_paths if p.endswith(".php") and (p.startswith("tests/") or p.startswith("website/tests/"))]
    py_paths = [p for p in all_paths if p.endswith(".py") and (p.startswith("tests/") or p.startswith("dev/") or p.startswith("tools/") or p.startswith("scripts/"))]

    php_files = inspect_php_files(repo, php_test_paths)
    for entry in php_files:
        entry["role"] = "support" if "/Support/" in entry["path"] else "test"

    py_files = [inspect_python_file(repo, p) for p in py_paths]
    for entry in py_files:
        p = entry["path"]
        if p.startswith("tests/test_") or p.startswith("dev/tests/test_"):
            entry["role"] = "test"
        elif p.startswith("dev/testkit/"):
            entry["role"] = "testkit"
        elif p.startswith("dev/harness/") or p.startswith("dev/"):
            entry["role"] = "harness"
        else:
            entry["role"] = "tool"

    workflows = inspect_workflows(repo)

    php_loc = sum(f["lines"] for f in php_files)
    py_loc = sum(f["lines"] for f in py_files)
    wf_loc = sum(w["lines"] for w in workflows)
    php_methods = sum(len(f["test_methods"]) for f in php_files)
    php_static_asserts = sum(m["static_asserts"] for f in php_files for m in f["test_methods"].values())
    py_methods = sum(len(f["test_methods"]) for f in py_files)
    py_static_asserts = sum(m["static_asserts"] for f in py_files for m in f["test_methods"].values())

    return {
        "summary": {
            "total_surface_loc": php_loc + py_loc + wf_loc,
            "php_test_files": sum(1 for f in php_files if f["role"] == "test"),
            "php_support_files": sum(1 for f in php_files if f["role"] == "support"),
            "php_loc": php_loc,
            "php_test_methods": php_methods,
            "php_static_asserts": php_static_asserts,
            "python_test_files": sum(1 for f in py_files if f["role"] == "test"),
            "python_support_files": sum(1 for f in py_files if f["role"] != "test"),
            "python_loc": py_loc,
            "python_test_methods": py_methods,
            "python_static_asserts": py_static_asserts,
            "workflow_files": len(workflows),
            "workflow_loc": wf_loc,
            "ci_runner_slots": sum(w["runner_slots"] for w in workflows),
            "ci_setup_php_slots": sum(w["setup_php_slots"] for w in workflows),
            "ci_composer_install_steps": sum(w["composer_install_steps"] for w in workflows),
        },
        "php": php_files,
        "python": py_files,
        "workflows": workflows,
    }


def format_markdown(inv: dict[str, Any]) -> str:
    s = inv["summary"]
    lines = [
        "# Symple Testing & CI Inventory",
        "",
        "| Metric | Value |",
        "|---|---:|",
        f"| Total test + harness + CI LOC | {s['total_surface_loc']} |",
        f"| PHP test / support files | {s['php_test_files']} / {s['php_support_files']} ({s['php_loc']} LOC, {s['php_test_methods']} test methods) |",
        f"| Python test / support files | {s['python_test_files']} / {s['python_support_files']} ({s['python_loc']} LOC, {s['python_test_methods']} test methods) |",
        f"| GitHub Actions workflows | {s['workflow_files']} ({s['workflow_loc']} LOC) |",
        f"| CI runner slots | {s['ci_runner_slots']} |",
        f"| CI `setup-php` boots | {s['ci_setup_php_slots']} |",
        f"| CI `composer install/update` steps | {s['ci_composer_install_steps']} |",
        "",
        "## Workflows",
        "",
        "| Workflow | LOC | Runner slots | `setup-php` | Jobs |",
        "|---|---:|---:|---:|---|",
    ]
    for w in inv["workflows"]:
        lines.append(f"| `{w['path']}` | {w['lines']} | {w['runner_slots']} | {w['setup_php_slots']} | {', '.join(w['jobs'])} |")
    return "\n".join(lines) + "\n"


def main(argv: list[str] | None = None) -> int:
    inv = collect_inventory(ROOT)
    if argv and "--markdown" in argv:
        print(format_markdown(inv), end="")
    else:
        print(json.dumps(inv, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
