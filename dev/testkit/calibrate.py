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
from dataclasses import dataclass, field, replace
from hashlib import sha256
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time
from typing import Any
import xml.etree.ElementTree as ET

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
    witness: str = ""
    assertion: str = ""
    preceding_line: str = ""
    dataset: str = ""


CONFLICT = """if ([] !== $failedRestores) {
            return new TransactionResult(
                status: TransactionResult::STATUS_ROLLBACK_FAILED,
                applied: false,
                recoveryPending: true,
                journalPath: $journalPath,
                rolledBack: [],"""
RECOVERY = Mutant(
    id="M15_recovery_transient_write",
    kind="fault",
    suite="php",
    file="src/Engine/PatchTransaction.php",
    target=CONFLICT,
    replacement=CONFLICT.replace("return new TransactionResult(", """$first = $writes[0] ?? null;
            if (null !== $first && $this->fileStore->exists($first['path'])) {
                $saved = $this->fileStore->read($first['path']);
                if (hash_equals($first['after_sha256'], hash('sha256', $saved))) {
                    $this->fileStore->writeAtomic($first['path'], $first['original_bytes']);
                    $this->fileStore->writeAtomic($first['path'], $saved);
                }
            }
            return new TransactionResult("""),
    description="Roll back the first applied write and put it back before reporting a recovery conflict.",
    witness="Contract.RecoveryTraceTest::testRecoveryTracesMatchTheContract",
    assertion="Conflicted recovery must not attempt any mutation",
)


MUTANTS: tuple[Mutant, ...] = (
    Mutant(
        id="M01_patch_commit_finalize",
        witness="Contract.PatchTransactionFaultTest::testCommitFinalizationDoubleFailureAndInterveningEditNeverUndoCommittedWork",
        assertion="STATUS_COMMIT_UNFINALIZED, $committed->status",
        kind="fault",
        suite="php",
        file="src/Engine/PatchTransaction.php",
        target="$unfinalized = !$markedCommitted && null !== $remainingJournal;",
        replacement="$unfinalized = false;",
        description="Report success when commit marker write AND journal removal both fail.",
    ),
    Mutant(
        id="M02_patch_recovery_external_edit",
        witness="Contract.PatchTransactionFaultTest::testRecoveryPreservesExternalEditsToUnreachedTouchedAndHardCrashFiles",
        assertion="$moveConflict->rolledBack",
        kind="fault",
        suite="php",
        file="src/Engine/PatchTransaction.php",
        target="if ($fromExists && !hash_equals($origSha, $this->fileStore->sha256($from))) {",
        replacement="if (false && $fromExists && !hash_equals($origSha, $this->fileStore->sha256($from))) {",
        description="Disable move external-modification guard during crash recovery.",
    ),
    Mutant(
        id="M03_calibration_empty_controls",
        witness="Contract.CalibrationHarnessContractTest::testEmptyControlsAndOrphanControlsFailClosed",
        assertion="$emptyReport[",
        kind="fault",
        suite="php",
        file="src/Engine/CalibrationHarness.php",
        target="if (!$hasControls) {",
        replacement="if (false && !$hasControls) {",
        description="Allow observer calibration to report calibrated when control sets are empty.",
    ),
    Mutant(
        id="M04_docs_include_subsections_mate",
        witness="DocsIndexTest::testListOutlineReadSectionAndIgnoresFencedHashes",
        assertion="$mateOwn[",
        kind="fault",
        suite="php",
        file="src/Mate/Capabilities.php",
        target="'include_subsections' => $includeSubsections,",
        replacement="'include_subsections' => 'section' === $action ? true : $includeSubsections,",
        description="Ignore explicit includeSubsections=false for Mate docs section.",
    ),
    Mutant(
        id="M05_worker_safety_array_dim_mutation",
        witness="Contract.AdaptersSemanticContractTest::testTestCoverageStrengthAndWorkerSafetyEndToEndFromPhpAst",
        assertion="assertNotEmpty($normalFinding)",
        kind="fault",
        suite="php",
        file="src/Adapter/Source/PhpAstFactSource.php",
        target="while ($target instanceof ArrayDimFetch) {\n                    $target = $target->var;\n                }",
        replacement="// mutated: skip ArrayDimFetch unwrap",
        description="Miss $this->items[$k] = ... array-dim mutations in WorkerSafety (bug fixed during rationalization).",
    ),
    Mutant(
        id="M06_docs_duplicate_heading_slug",
        witness="DocsIndexTest::testReplaceInsertCommentsDuplicatesAndPathSafety",
        assertion="'dups', 'overview', 'overview-1', 'overview-2'",
        kind="fault",
        suite="php",
        file="src/DocsIndex.php",
        target="while (isset($usedSlugs[$base.'-'.$suffix])) {\n            ++$suffix;\n        }",
        replacement="if (false) { ++$suffix; }",
        description="Skip collision avoidance for explicitly suffixed duplicate Markdown headings.",
    ),
    Mutant(
        id="M07_env_key_freshness",
        witness="PreparationSnapshotTest::testFreshnessTracksAssetsTranslationsAndEnvKeysWhileExcludingSecretsAndValues",
        assertion="assertSame('stale', $snapshot->readiness",
        preceding_line="->write('.env',",
        kind="fault",
        suite="php",
        file="src/Preparation/PreparationSnapshot.php",
        target="$entries['env_keys:.env'] = self::envTemplateKeys($root);",
        replacement="$entries['env_keys:.env'] = null;",
        description="Stop tracking root .env declared key names in preparation freshness fingerprint.",
    ),
    Mutant(
        id="M08_mate_negative_depth_coercion",
        witness="SymfonyGraphTest::testGraphFailsClosedOnStaleTemplateInvalidArgumentsAndTruncatesConsistently",
        assertion="->mate('graph', ['action' => 'neighbors', 'query' => 'route:app_home', 'depth' => -1]",
        kind="fault",
        suite="php",
        file="src/Mate/Capabilities.php",
        target="'depth' => 0 === $depth ? '' : $depth,",
        replacement="'depth' => $depth <= 0 ? '' : $depth,",
        description="Coerce negative Mate graph depth to default instead of rejecting.",
    ),
    Mutant(
        id="M09_auto_setup_opt_out",
        witness="ComposerPluginTest::testComposerSkipsBootstrapAndDiscovery",
        assertion="assertSame($before, $this->workspace->snapshot",
        dataset="explicit opt-out",
        kind="fault",
        suite="php",
        file="src/Composer/Plugin.php",
        target="if (!$cfg->autoSetup) {\n            return;\n        }",
        replacement="if (false && !$cfg->autoSetup) {\n            return;\n        }",
        description="Bypass explicit extra.symple.auto-setup: false opt-out in Composer plugin.",
    ),
    Mutant(
        id="M10_resolution_priority_swap",
        witness="Contract.ResolutionParityContractTest::testStrictTotalOrderAcrossAllTwentyKindsAndWorkspaceModelAmbiguity",
        assertion="array_flip($authoritativeOrder), SymfonyGraph::KIND_PRIORITY",
        kind="fault",
        suite="php",
        file="src/SymfonyGraph.php",
        target="'route' => 0,\n        'template' => 1,",
        replacement="'route' => 1,\n        'template' => 0,",
        description="Swap route vs template resolution precedence in SymfonyGraph.",
    ),
    Mutant(
        id="M11_security_unprotected_route",
        witness="Contract.WorkspaceModelContractTest::testGenuineSubstitutabilityRunsRealObserversOnPureInMemoryFactSources",
        assertion="assertNotEmpty(array_filter(",
        kind="fault",
        suite="php",
        file="src/Adapter/Observer/SecurityObserver.php",
        target="if (!$hasAccessRoles && !isset($protectedTargets[$routeId])) {",
        replacement="if (false && !$hasAccessRoles && !isset($protectedTargets[$routeId])) {",
        description="Suppress unprotected_mutating_route findings in SecurityObserver.",
    ),
    Mutant(
        id="M12_ci_changes_fail_open",
        witness="test_ci_changes.CiChangesClassificationTest.test_unknown_unsafe_and_non_pr_events_fail_closed",
        dataset="paths=[]",
        assertion='self.assertTrue(decision["verify"] and decision["archive_consumer"] and decision["providers"])',
        kind="fault",
        suite="python",
        file="tools/ci-changes.py",
        target="    if not raw_paths:",
        replacement="    if False:",
        description="Make empty changed-path list fail open to repo-docs-only in tools/ci-changes.py.",
    ),
    Mutant(
        id="M13_intel_untested_keystone",
        witness="ApplicationIntelligenceTest::testBriefingDomainsKeystonesAndAllFourteenAnomalyCategoriesWithWorkerEscalation",
        assertion="Expected anomaly detector did not fire: untested_keystone",
        kind="fault",
        suite="php",
        file="src/ApplicationIntelligence.php",
        target="if (!$ks['tested'] && $ks['blast_radius'] >= 3) {",
        replacement="if (false && !$ks['tested'] && $ks['blast_radius'] >= 3) {",
        description="Suppress untested_keystone anomaly in ApplicationIntelligence.",
    ),
    Mutant(
        id="M14_operations_ast_dispatch",
        witness="AstQueryTest::testOperationsCliAndMateAstSurfaceValidatesLanguagePathEscapesAndLimit",
        assertion="assertSame(1, $res['data']['total'])",
        kind="fault",
        suite="php",
        file="src/Operations.php",
        target="'ast' => $this->astQuery->query(\n                    $root,\n                    (string) ($arguments['language'] ?? 'php'),\n                    $arguments,\n                ),",
        replacement="'ast' => ['status' => 'completed', 'summary' => 'mutated', 'matches' => [], 'total' => 0],",
        description="Short-circuit Operations('ast') dispatch to empty matches.",
    ),
    RECOVERY,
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


def judge(kind: str, baseline: str, application: str, outcome: str) -> str:
    """Finite verdict function shared with the AnTT decision table."""
    if baseline != "healthy" or application != "applied":
        return "inconclusive"
    return {
        ("fault", "attributable"): "caught_fault",
        ("fault", "passed"): "escaped_fault",
        ("negative_control", "attributable"): "false_positive",
        ("negative_control", "passed"): "true_negative",
    }.get((kind, outcome), "inconclusive")


@dataclass
class Run:
    tests: list[str] = field(default_factory=list)
    failures: dict[str, str] = field(default_factory=dict)
    errors: list[str] = field(default_factory=list)
    exit_code: int | None = None
    duration_s: float = 0.0

    @property
    def clean(self) -> bool:
        return bool(self.tests) and not self.errors and not self.failures and self.exit_code == 0

    def evidence(self) -> dict[str, Any]:
        # Keep method IDs, never local paths, captured test output or exception payloads.
        return {
            "tests_run": len(self.tests), "failed_tests": sorted(self.failures), "errors": self.errors,
            "exit_code": self.exit_code, "duration_s": self.duration_s,
        }


def _php_report(path: Path) -> Run:
    run = Run()
    for case in ET.parse(path).iter("testcase"):
        if case.find("skipped") is not None:
            continue
        cls = case.attrib["classname"].removeprefix("Minspec.Symple.Tests.")
        test = cls + "::" + case.attrib["name"]
        run.tests.append(test)
        if case.find("error") is not None:
            run.errors.append(test)
        if case.find("failure") is not None:
            run.failures[test] = case.findtext("failure") or ""
    return run


def _record_unittest(output: Path) -> None:
    """Called in a new interpreter rooted at the disposable checkout."""
    import unittest

    class Recorder(unittest.TextTestResult):
        def startTest(self, test: unittest.TestCase) -> None:
            super().startTest(test)
            tests.append(test.id())

    tests: list[str] = []
    suite = unittest.defaultTestLoader.discover("tests")
    result = unittest.TextTestRunner(resultclass=Recorder).run(suite)
    skipped = {test.id() for test, _ in result.skipped}
    output.write_text(json.dumps({
        "tests": [test for test in tests if test not in skipped],
        "failures": {test.id(): trace for test, trace in result.failures},
        "errors": [test.id() for test, _ in result.errors] + [test.id() for test in result.unexpectedSuccesses],
    }), encoding="utf-8")
    raise SystemExit(0 if result.wasSuccessful() else 1)


def _run_suite(work: Path, suite: str, traces: dict[str, Any] | None = None, label: str = "",
               *, without_trace: bool = False) -> Run:
    start = time.monotonic()
    env = os.environ.copy()
    env.pop("SYMPLE_ANTT_TRACE", None)
    with tempfile.TemporaryDirectory(prefix="symple-results-") as directory:
        output = Path(directory) / "results"
        trace = Path(directory) / "trace.json"
        if traces is not None:
            env["SYMPLE_ANTT_TRACE"] = str(trace)
        if suite == "php":
            cmd = ["php", "vendor/bin/phpunit", "--log-junit", str(output)]
            if without_trace:
                cmd.extend(["--exclude-filter", RECOVERY.witness.split("::")[1]])
        else:
            # Use this runner even when calibrating a different checkout via --repo.
            cmd = [sys.executable, "-B", "-c",
                   "import runpy, sys, pathlib; runpy.run_path(sys.argv[1])['_record_unittest'](pathlib.Path(sys.argv[2]))",
                   str(Path(__file__).resolve()), str(output)]
        code = None
        try:
            code = subprocess.run(cmd, cwd=work, env=env, capture_output=True, timeout=120).returncode
            run = _php_report(output) if suite == "php" else Run(**json.loads(output.read_text(encoding="utf-8")))
            if not run.tests:
                run.errors.append("empty_suite")
            if code != int(bool(run.failures)):
                run.errors.append("unexpected_exit")
        except subprocess.TimeoutExpired:
            run = Run(errors=["timeout"])
        except (OSError, ValueError, KeyError, TypeError, ET.ParseError) as error:
            run = Run(errors=["runner_unavailable" if code is None else "invalid_report", type(error).__name__])
        if traces is not None:
            try:
                data = json.loads(trace.read_text(encoding="utf-8"))
                if not isinstance(data, list) or not data:
                    raise ValueError("missing_trace")
                traces[label] = data
            except (OSError, ValueError):
                run.errors.append("invalid_trace")
    run.duration_s = round(time.monotonic() - start, 3)
    run.exit_code = code
    return run


def _matches(work: Path, mutant: Mutant, test: str, failure: str) -> bool:
    """Bind a failure to its test and to an assertion site or explicit message."""
    if test.partition(" ")[0] != mutant.witness or mutant.dataset not in test:
        return False
    if mutant.suite == "python":
        return any(line.strip() == mutant.assertion for line in failure.splitlines())
    if mutant.id == "M13_intel_untested_keystone" or mutant == RECOVERY:
        return mutant.assertion in failure
    # Use the JUnit stack frame to locate the failed assertion; no fixed line numbers.
    relative = "tests/" + test.partition("::")[0].replace(".", "/") + ".php"
    source = work / relative
    if not source.is_file():
        return False
    lines = source.read_text(encoding="utf-8").splitlines()
    for frame in failure.splitlines():
        file, _, number = frame.strip().replace("\\", "/").rpartition(":")
        if file.endswith(relative) and number.isdecimal() and 1 <= int(number) <= len(lines):
            index = int(number) - 1
            return mutant.assertion in lines[index] and (
                not mutant.preceding_line or (index > 0 and mutant.preceding_line in lines[index - 1])
            )
    return False


def _trial(work: Path, mutant: Mutant, base: Run, traces: dict[str, Any] | None = None,
           *, without_trace: bool = False) -> dict[str, Any]:
    row: dict[str, Any] = {
        "id": mutant.id, "kind": mutant.kind, "suite": mutant.suite, "file": mutant.file,
        "description": mutant.description, "witness": mutant.witness, "assertion": mutant.assertion,
        "matched_tests": [],
        "baseline": "healthy" if base.clean else "unhealthy",
        "application": "unapplied", "outcome": "execution_error",
    }
    path = work / mutant.file
    run = Run()
    if not base.clean:
        mode = "baseline_failed"
    elif not path.is_file() or path.resolve() != path:
        mode = "missing_or_linked_file"
    # unittest counts parent methods on start, then identifies failed subtests separately.
    elif mutant.witness and not any(test.partition(" ")[0] == mutant.witness
                                    and (mutant.suite == "python" or mutant.dataset in test) for test in base.tests):
        mode = "missing_witness"
    else:
        original = path.read_bytes()
        occurrences = original.count(mutant.target.encode())
        if occurrences != 1 or mutant.target == mutant.replacement:
            mode = "target_not_found" if not occurrences else "ambiguous_or_unchanged"
        else:
            mode = "primary"
            planted = original.replace(mutant.target.encode(), mutant.replacement.encode(), 1)
            row.update(application="applied", original_sha256=sha256(original).hexdigest(),
                       mutated_sha256=sha256(planted).hexdigest())
            try:
                path.write_bytes(planted)
                run = _run_suite(work, mutant.suite, traces, "mutated" if mutant == RECOVERY else "control",
                                 without_trace=without_trace)
            finally:
                path.write_bytes(original)
            if sorted(base.tests) != sorted(run.tests):
                run.errors.append("suite_changed")
            if run.clean:
                row["outcome"] = "passed"
            elif run.exit_code == 1 and run.failures and not run.errors:
                row["matched_tests"] = sorted(
                    test for test, failure in run.failures.items()
                    if mutant.kind == "negative_control" or _matches(work, mutant, test, failure)
                )
                row["outcome"] = "attributable" if row["matched_tests"] else "unrelated"
    verdict = judge(mutant.kind, row["baseline"], row["application"], row["outcome"])
    return {**row, **run.evidence(), "mode": mode, "verdict": verdict}


def _prepare_copy(source_repo: Path, vendor_source: Path, temp_root: Path) -> Path:
    """Copy source_repo with a REAL vendor/composer map so PHP autoloads dest/src/ & dest/tests/."""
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
    if not vendor_source.is_dir():
        return dest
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


def run_calibration(source_repo: Path = ROOT, vendor_source: Path | None = None, *,
                    compare_recovery: bool = False) -> dict[str, Any]:
    vendor = vendor_source or (source_repo / "vendor")
    if not vendor.is_dir() and not vendor_source:
        vendor = ROOT / "vendor"
    report: dict[str, Any] = {"repo": source_repo.name}
    traces = report.setdefault("recovery", {}) if compare_recovery else None
    with tempfile.TemporaryDirectory(prefix="symple-calibrate-") as directory:
        work = _prepare_copy(source_repo, vendor, Path(directory))
        if compare_recovery:
            # A and B differ by exactly one test. Keep the recorder self-test in both.
            without = _run_suite(work, "php", without_trace=True)
            legacy = next(m for m in MUTANTS if m.id == "M02_patch_recovery_external_edit")
            challenge = replace(RECOVERY, witness=legacy.witness, assertion=legacy.assertion)
            before = _trial(work, challenge, without, without_trace=True)

        bases = {"php": _run_suite(work, "php", traces, "clean"), "python": _run_suite(work, "python")}
        report["baselines"] = {suite: run.evidence() for suite, run in bases.items()}
        report["population"] = {suite: sorted(run.tests) for suite, run in bases.items()}
        results = [
            _trial(work, mutant, bases[mutant.suite], traces if mutant == RECOVERY or
                   (mutant.kind == "negative_control" and mutant.suite == "php") else None)
            for mutant in MUTANTS
        ]
        report["results"] = results

    verdicts = [row["verdict"] for row in results]
    faults = sum(row["kind"] == "fault" for row in results)
    controls = len(results) - faults
    summary = {
        "total_faults": faults,
        "caught_faults": verdicts.count("caught_fault"),
        "escaped_faults": verdicts.count("escaped_fault"),
        "total_negative_controls": controls,
        "true_negatives": verdicts.count("true_negative"),
        "false_positives": verdicts.count("false_positive"),
        "inconclusive": verdicts.count("inconclusive"),
    }
    passed = summary["caught_faults"] == faults > 0 and summary["true_negatives"] == controls > 0
    if compare_recovery:
        after = next(row for row in results if row["id"] == RECOVERY.id)
        paired = (before["verdict"] != "inconclusive" and after["verdict"] != "inconclusive"
                  and before["mutated_sha256"] == after["mutated_sha256"]
                  and sorted(without.tests + [RECOVERY.witness]) == sorted(bases["php"].tests))
        report["comparison"] = {
            "baseline": without.evidence(), "without_trace": before, "with_trace": after, "paired": paired,
            "added_detection": paired and before["verdict"] == "escaped_fault" and after["verdict"] == "caught_fault",
        }
        # A future regression test may independently catch the challenge in A.
        passed = passed and paired
    report["summary"] = {**summary, "passed": passed}
    return report


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", type=Path, default=ROOT, help="Checkout to calibrate (defaults to current repository)")
    parser.add_argument("--vendor", type=Path, default=None, help="Existing vendor/ directory to reuse")
    parser.add_argument("--json-out", type=Path, default=None, help="Write full JSON report to this path")
    parser.add_argument("--compare-recovery", action="store_true", help="Pair M15 with a run excluding the recovery trace assertion")
    args = parser.parse_args(argv)

    report = run_calibration(args.repo.resolve(), args.vendor.resolve() if args.vendor else None,
                             compare_recovery=args.compare_recovery)
    if args.json_out:
        args.json_out.parent.mkdir(parents=True, exist_ok=True)
        args.json_out.write_text(json.dumps(report, indent=2) + "\n", encoding="utf-8")

    s = report["summary"]
    for row in report["results"]:
        print(f"{row['id']:38s} {row['kind']:16s} {row['verdict']:15s} {row['duration_s']:5.2f}s  ({row['mode']})")
    if "comparison" in report:
        pair = report["comparison"]
        print(f"M15 without trace: {pair['without_trace']['verdict']}, with trace: {pair['with_trace']['verdict']}, paired: {pair['paired']}")
    print(f"\nCalibration summary: {s['caught_faults']}/{s['total_faults']} faults caught, {s['escaped_faults']} escaped, "
          f"{s['false_positives']} false positives, {s['inconclusive']} inconclusive.")
    return 0 if s["passed"] else 1


if __name__ == "__main__":
    raise SystemExit(main())
