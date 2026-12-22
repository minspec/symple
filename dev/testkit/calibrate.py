#!/usr/bin/env python3
"""Real planted-defect mutation and negative-control effectiveness suite.

Copies a checkout into an isolated disposable workspace (with real vendor/composer
autoload maps so PHP always loads the mutated workspace's src/), verifies the
unmutated baseline passes first, then applies real production defects and
harmless negative controls and reports caught faults, escaped faults, and false
positives.
"""
from __future__ import annotations

import argparse
from dataclasses import dataclass
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time
from typing import Any

ROOT = Path(__file__).resolve().parents[2]


@dataclass(frozen=True)
class Mutant:
    id: str
    kind: str  # "fault" or "negative_control"
    suite: str  # "php" or "python"
    file: str
    target: str
    replacement: str
    description: str
    alt_target: str | None = None
    alt_replacement: str | None = None


MUTANTS: tuple[Mutant, ...] = (
    Mutant(
        id="M01_patch_commit_finalize",
        kind="fault",
        suite="php",
        file="src/Engine/PatchTransaction.php",
        target="$unfinalized = !$markedCommitted && null !== $remainingJournal;",
        replacement="$unfinalized = false;",
        description="Report success when commit marker write AND journal removal both fail.",
    ),
    Mutant(
        id="M02_patch_recovery_external_edit",
        kind="fault",
        suite="php",
        file="src/Engine/PatchTransaction.php",
        target="if ($fromExists && !hash_equals($origSha, $this->fileStore->sha256($from))) {",
        replacement="if (false && $fromExists && !hash_equals($origSha, $this->fileStore->sha256($from))) {",
        description="Disable move external-modification guard during crash recovery.",
    ),
    Mutant(
        id="M03_calibration_empty_controls",
        kind="fault",
        suite="php",
        file="src/Engine/CalibrationHarness.php",
        target="if (!$hasControls) {",
        replacement="if (false && !$hasControls) {",
        description="Allow observer calibration to report calibrated when control sets are empty.",
    ),
    Mutant(
        id="M04_docs_include_subsections_mate",
        kind="fault",
        suite="php",
        file="src/Mate/Capabilities.php",
        target="$effectiveInclude = $includeSubsections ?? in_array(strtolower(trim($action)), ['section', 'read-section'], true);",
        replacement="$effectiveInclude = in_array(strtolower(trim($action)), ['section', 'read-section'], true) ? true : (bool) $includeSubsections;",
        description="Force includeSubsections=true for Mate docs section/read-section (bug fixed during rationalization).",
        alt_target="bool $includeSubsections = false,",
        alt_replacement="bool $includeSubsections = false, /* baseline already broken */",
    ),
    Mutant(
        id="M05_worker_safety_array_dim_mutation",
        kind="fault",
        suite="php",
        file="src/Adapter/Source/PhpAstFactSource.php",
        target="while ($target instanceof ArrayDimFetch) {\n                    $target = $target->var;\n                }",
        replacement="// mutated: skip ArrayDimFetch unwrap",
        description="Miss $this->items[$k] = ... array-dim mutations in WorkerSafety (bug fixed during rationalization).",
        alt_target="if ($target instanceof PropertyFetch && $target->var instanceof Variable && 'this' === $target->var->name && $target->name instanceof Identifier) {",
        alt_replacement="if (false && $target instanceof PropertyFetch && $target->var instanceof Variable && 'this' === $target->var->name && $target->name instanceof Identifier) {",
    ),
    Mutant(
        id="M06_docs_duplicate_heading_slug",
        kind="fault",
        suite="php",
        file="src/DocsIndex.php",
        target="while (isset($usedSlugs[$base.'-'.$suffix])) {\n            ++$suffix;\n        }",
        replacement="if (false) { ++$suffix; }",
        description="Skip collision avoidance for explicitly suffixed duplicate Markdown headings.",
    ),
    Mutant(
        id="M07_env_key_freshness",
        kind="fault",
        suite="php",
        file="src/Preparation/PreparationSnapshot.php",
        target="$entries['env_keys:.env'] = self::envTemplateKeys($root);",
        replacement="$entries['env_keys:.env'] = null;",
        description="Stop tracking root .env declared key names in preparation freshness fingerprint.",
    ),
    Mutant(
        id="M08_mate_negative_depth_coercion",
        kind="fault",
        suite="php",
        file="src/Mate/Capabilities.php",
        target="'depth' => 0 === $depth ? '' : $depth,",
        replacement="'depth' => $depth <= 0 ? '' : $depth,",
        description="Coerce negative Mate graph depth to default instead of rejecting.",
    ),
    Mutant(
        id="M09_auto_setup_opt_out",
        kind="fault",
        suite="php",
        file="src/Composer/Plugin.php",
        target="if (!$cfg->autoSetup) {\n            return;\n        }",
        replacement="if (false && !$cfg->autoSetup) {\n            return;\n        }",
        description="Bypass explicit extra.symple.auto-setup: false opt-out in Composer plugin.",
    ),
    Mutant(
        id="M10_resolution_priority_swap",
        kind="fault",
        suite="php",
        file="src/SymfonyGraph.php",
        target="'route' => 0,\n        'template' => 1,",
        replacement="'route' => 1,\n        'template' => 0,",
        description="Swap route vs template resolution precedence in SymfonyGraph.",
    ),
    Mutant(
        id="M11_security_unprotected_route",
        kind="fault",
        suite="php",
        file="src/Adapter/Observer/SecurityObserver.php",
        target="if (!$hasAccessRoles && !isset($protectedTargets[$routeId])) {",
        replacement="if (false && !$hasAccessRoles && !isset($protectedTargets[$routeId])) {",
        description="Suppress unprotected_mutating_route findings in SecurityObserver.",
    ),
    Mutant(
        id="M12_ci_changes_fail_open",
        kind="fault",
        suite="python",
        file="tools/ci-changes.py",
        target='    if not raw_paths:\n        return full_decision(',
        replacement='    if not raw_paths:\n        return {"verify": True, "lint": True, "test": True, "harness": False, "archive_consumer": False, "providers": False, "arm64_recipe": False, "classification": "repo-docs-only", "reason": "mutated", "providers_reason": "mutated"} # ',
        description="Make empty changed-path list fail open to repo-docs-only in tools/ci-changes.py.",
    ),
    Mutant(
        id="M13_intel_untested_keystone",
        kind="fault",
        suite="php",
        file="src/ApplicationIntelligence.php",
        target="if (!$ks['tested'] && $ks['blast_radius'] >= 3) {",
        replacement="if (false && !$ks['tested'] && $ks['blast_radius'] >= 3) {",
        description="Suppress untested_keystone anomaly in ApplicationIntelligence.",
    ),
    Mutant(
        id="M14_operations_ast_dispatch",
        kind="fault",
        suite="php",
        file="src/Operations.php",
        target="'ast' => $this->astQuery->query(\n                    $root,\n                    (string) ($arguments['language'] ?? 'php'),\n                    $arguments,\n                ),",
        replacement="'ast' => ['status' => 'completed', 'summary' => 'mutated', 'matches' => [], 'total' => 0],",
        description="Short-circuit Operations('ast') dispatch to empty matches.",
    ),
    Mutant(
        id="N01_harmless_docblock_comment",
        kind="negative_control",
        suite="php",
        file="src/SymfonyGraph.php",
        target="final class SymfonyGraph",
        replacement="// Harmless negative-control comment\nfinal class SymfonyGraph",
        description="Behavior-preserving comment in SymfonyGraph must NOT break any test.",
    ),
    Mutant(
        id="N02_harmless_whitespace_ci",
        kind="negative_control",
        suite="python",
        file="tools/ci-changes.py",
        target="def is_commit_sha(value: str) -> bool:",
        replacement="# Harmless negative-control comment\ndef is_commit_sha(value: str) -> bool:",
        description="Behavior-preserving comment in tools/ci-changes.py must NOT break any test.",
    ),
)


def _apply_mutant(workspace: Path, mutant: Mutant) -> tuple[bool, str]:
    path = workspace / mutant.file
    if not path.is_file():
        return False, "missing_file"
    content = path.read_text(encoding="utf-8")
    if mutant.target in content:
        if mutant.id == "M12_ci_changes_fail_open":
            # Replace the entire `if not raw_paths:` block cleanly via AST/line indentation.
            lines = content.splitlines(keepends=True)
            out: list[str] = []
            idx = 0
            replaced = False
            while idx < len(lines):
                if not replaced and lines[idx].strip() == "if not raw_paths:":
                    out.append(lines[idx])
                    out.append('        return {"verify": True, "lint": True, "test": True, "harness": False, "archive_consumer": False, "providers": False, "arm64_recipe": False, "classification": "repo-docs-only", "reason": "mutated", "providers_reason": "mutated"}\n')
                    idx += 1
                    while idx < len(lines) and (lines[idx].startswith("        ") or lines[idx].strip() == ""):
                        idx += 1
                    replaced = True
                    continue
                out.append(lines[idx])
                idx += 1
            path.write_text("".join(out), encoding="utf-8")
            return replaced, "primary"
        path.write_text(content.replace(mutant.target, mutant.replacement, 1), encoding="utf-8")
        return True, "primary"
    if mutant.alt_target and mutant.alt_replacement and mutant.alt_target in content:
        path.write_text(content.replace(mutant.alt_target, mutant.alt_replacement, 1), encoding="utf-8")
        return True, "baseline_equivalent"
    return False, "target_not_found"


def _run_suite(workspace: Path, suite: str) -> tuple[int, float, str]:
    prefix = ["taskset", "-c", "0-19"] if shutil.which("taskset") else []
    start = time.monotonic()
    if suite == "php":
        cmd = [*prefix, "php", str(workspace / "vendor/bin/phpunit"), "--stop-on-failure"]
        proc = subprocess.run(cmd, cwd=workspace, capture_output=True, text=True, timeout=120)
        return proc.returncode, round(time.monotonic() - start, 3), (proc.stdout + proc.stderr)[-800:]
    cmd = [*prefix, sys.executable, "-m", "unittest", "discover", "-s", "tests", "-p", "test_*.py"]
    proc = subprocess.run(cmd, cwd=workspace, capture_output=True, text=True, timeout=60)
    return proc.returncode, round(time.monotonic() - start, 3), (proc.stdout + proc.stderr)[-800:]


def _prepare_copy(source_repo: Path, vendor_source: Path) -> Path:
    """Copy source_repo with a REAL vendor/composer map so PHP autoloads dest/src/ & dest/tests/."""
    temp_root = Path(tempfile.mkdtemp(prefix="symple-calibrate-"))
    dest = temp_root / "repo"

    def _ignore(directory: str, names: list[str]) -> set[str]:
        rel = Path(directory).relative_to(source_repo).as_posix() if Path(directory) != source_repo else ""
        ignored = {"__pycache__", ".phpunit.cache", "node_modules", "var", "out"}
        if rel == "":
            ignored |= {"vendor", ".git"}
        elif rel in ("website", "dev/app"):
            ignored.add("vendor")
        return ignored & set(names)

    shutil.copytree(source_repo, dest, ignore=_ignore, symlinks=True)

    # Materialize dest/vendor with real autoload.php + composer/ + bin/ and symlinked third-party org dirs
    # so Composer's `$baseDir = dirname($vendorDir)` ALWAYS points to `dest`, NEVER back to source_repo!
    dest_vendor = dest / "vendor"
    dest_vendor.mkdir()
    for entry in vendor_source.iterdir():
        target = dest_vendor / entry.name
        if entry.name == "autoload.php":
            shutil.copy2(entry, target)
        elif entry.name in ("composer", "bin"):
            shutil.copytree(entry, target, symlinks=True)
        else:
            target.symlink_to(entry.resolve())
    return dest


def run_calibration(source_repo: Path = ROOT, vendor_source: Path | None = None) -> dict[str, Any]:
    vendor = vendor_source or (source_repo / "vendor")
    if not vendor.is_dir():
        vendor = ROOT / "vendor"
    work = _prepare_copy(source_repo, vendor)
    results: list[dict[str, Any]] = []
    try:
        # Mandatory unmutated baseline health check so setup errors can never masquerade as caught faults.
        for suite in ("php", "python"):
            rc, dur, tail = _run_suite(work, suite)
            if rc != 0:
                raise RuntimeError(f"Unmutated {suite} baseline failed in {source_repo} (exit {rc}, {dur}s):\n{tail}")

        for mutant in MUTANTS:
            target_file = work / mutant.file
            original = target_file.read_text(encoding="utf-8") if target_file.is_file() else None
            applied, mode = _apply_mutant(work, mutant)
            if not applied:
                results.append({
                    "id": mutant.id,
                    "kind": mutant.kind,
                    "suite": mutant.suite,
                    "mode": mode,
                    "verdict": "not_applicable",
                    "duration_s": 0.0,
                    "description": mutant.description,
                })
                continue
            try:
                rc, dur, tail = _run_suite(work, mutant.suite)
            finally:
                if original is not None:
                    target_file.write_text(original, encoding="utf-8")
            if mutant.kind == "fault":
                verdict = "caught_fault" if rc != 0 else "escaped_fault"
            else:
                verdict = "true_negative" if rc == 0 else "false_positive"
            results.append({
                "id": mutant.id,
                "kind": mutant.kind,
                "suite": mutant.suite,
                "mode": mode,
                "verdict": verdict,
                "exit_code": rc,
                "duration_s": dur,
                "description": mutant.description,
                "excerpt": tail.strip().splitlines()[-1] if tail.strip() else "",
            })
    finally:
        shutil.rmtree(work.parent, ignore_errors=True)

    faults = [r for r in results if r["kind"] == "fault"]
    controls = [r for r in results if r["kind"] == "negative_control"]
    caught = sum(1 for r in faults if r["verdict"] == "caught_fault")
    escaped = sum(1 for r in faults if r["verdict"] == "escaped_fault")
    false_pos = sum(1 for r in controls if r["verdict"] == "false_positive")
    return {
        "repo": str(source_repo),
        "summary": {
            "total_faults": len(faults),
            "caught_faults": caught,
            "escaped_faults": escaped,
            "total_negative_controls": len(controls),
            "false_positives": false_pos,
            "passed": escaped == 0 and false_pos == 0,
        },
        "results": results,
    }


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", type=Path, default=ROOT, help="Checkout to calibrate (defaults to current repository)")
    parser.add_argument("--vendor", type=Path, default=None, help="Existing vendor/ directory to reuse")
    parser.add_argument("--json-out", type=Path, default=None, help="Write full JSON report to this path")
    args = parser.parse_args(argv)

    report = run_calibration(args.repo.resolve(), args.vendor.resolve() if args.vendor else None)
    if args.json_out:
        args.json_out.parent.mkdir(parents=True, exist_ok=True)
        args.json_out.write_text(json.dumps(report, indent=2) + "\n", encoding="utf-8")

    s = report["summary"]
    for row in report["results"]:
        print(f"{row['id']:38s} {row['kind']:16s} {row['verdict']:15s} {row['duration_s']:5.2f}s  ({row['mode']})")
    print(f"\nCalibration summary: {s['caught_faults']}/{s['total_faults']} faults caught, {s['escaped_faults']} escaped, {s['false_positives']} false positives.")
    return 0 if s["passed"] else 1


if __name__ == "__main__":
    raise SystemExit(main())
