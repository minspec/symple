"""Adversarial checks for the mutation experiment and its evidence adapters."""
from __future__ import annotations

from dataclasses import replace
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch
import xml.etree.ElementTree as ET

DEV = Path(__file__).resolve().parents[1]
if str(DEV) not in sys.path:
    sys.path.insert(0, str(DEV))

from testkit import calibrate as cal  # noqa: E402


class CalibrationTest(unittest.TestCase):
    def setUp(self) -> None:
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name).resolve()
        self.source = self.root / "subject.py"
        self.source.write_text("value = 1\n", encoding="utf-8")
        self.mutant = cal.Mutant("challenge", "fault", "python", "subject.py", "1", "2",
                                 "test fixture", "test_subject.Example.test_value",
                                 "self.assertEqual(1, subject.value)", dataset="value=1")
        (self.root / "tests").mkdir()

    def test_real_unittest_subtest_assertion_crash_control_and_escape(self):
        (self.root / "tests/test_subject.py").write_text(
            "import unittest, subject\n"
            "class Example(unittest.TestCase):\n"
            "    def test_value(self):\n"
            "        with self.subTest(value=1):\n"
            "            self.assertEqual(1, subject.value)\n",
            encoding="utf-8",
        )
        base = cal._run_suite(self.root, "python")
        self.assertTrue(base.clean, base.evidence())
        for change, verdict in [
            ({}, "caught_fault"),
            ({"assertion": "self.assertEqual(2, subject.value)"}, "inconclusive"),
            ({"dataset": "value=2"}, "inconclusive"),
            ({"replacement": "1 // 0"}, "inconclusive"),
            ({"replacement": "1 + 0"}, "escaped_fault"),
            ({"kind": "negative_control", "replacement": "1 # harmless"}, "true_negative"),
            ({"kind": "negative_control"}, "false_positive"),
        ]:
            with self.subTest(change=change):
                row = cal._trial(self.root, replace(self.mutant, **change), base)
                self.assertEqual(verdict, row["verdict"], row)
                self.assertEqual("value = 1\n", self.source.read_text(encoding="utf-8"))

    def test_missing_evidence_never_becomes_a_kill_or_an_escape(self):
        base = cal.Run(tests=[self.mutant.witness], exit_code=0)
        cases = [
            (self.mutant, cal.Run(exit_code=0)),
            (self.mutant, cal.Run(tests=base.tests, exit_code=1)),
            (replace(self.mutant, witness="missing"), base),
            (replace(self.mutant, file="missing"), base),
            (replace(self.mutant, target="missing"), base),
            (replace(self.mutant, target=" "), base),  # ambiguous
            (replace(self.mutant, replacement="1"), base),
        ]
        with patch.object(cal, "_run_suite") as run:
            for mutant, baseline in cases:
                row = cal._trial(self.root, mutant, baseline)
                self.assertEqual(("unapplied", "inconclusive"), (row["application"], row["verdict"]), row)
            run.assert_not_called()

    def test_missing_malformed_empty_or_timed_out_reports_fail_closed(self):
        for report in (None, "<broken", "<testsuites/>", "timeout"):
            def runner(cmd, **kwargs):
                if report == "timeout":
                    raise subprocess.TimeoutExpired(cmd, 120)
                if report is not None:
                    Path(cmd[-1]).write_text(report, encoding="utf-8")
                return subprocess.CompletedProcess(cmd, 0)

            with self.subTest(report=report), patch.object(subprocess, "run", side_effect=runner):
                run = cal._run_suite(self.root, "php")
                self.assertFalse(run.clean)
                self.assertTrue(run.errors)

    def test_phpunit_failure_requires_the_declared_method_and_assertion_frame(self):
        subject = replace(self.mutant, suite="php", witness="ExampleTest::testExample", assertion="assertSame", dataset="")
        source = self.root / "tests/ExampleTest.php"
        source.write_text("self::assertSame(1, $value);\nself::assertTrue(false);\n", encoding="utf-8")
        report = self.root / "results.xml"
        test = subject.witness + ' with data set "fresh"'
        base = cal.Run(tests=[test], exit_code=0)
        for event, line, exit_code, expected in [
            ("failure", 1, 1, "caught_fault"), ("failure", 2, 1, "inconclusive"),
            ("failure", 1, 139, "inconclusive"), ("error", 1, 1, "inconclusive"),
            ("skipped", 1, 0, "inconclusive"),
        ]:
            with self.subTest(event=event, line=line, code=exit_code):
                suite = ET.Element("testsuite")
                case = ET.SubElement(suite, "testcase", classname="Minspec.Symple.Tests.ExampleTest",
                                     name=test.split("::")[1])
                ET.SubElement(case, event).text = f"Failure\n{source}:{line}"
                ET.ElementTree(suite).write(report)
                observed = cal._php_report(report)
                observed.exit_code = exit_code
                with patch.object(cal, "_run_suite", return_value=observed):
                    row = cal._trial(self.root, subject, base)
                self.assertEqual(expected, row["verdict"], row)
                self.assertNotIn(str(self.root), json.dumps(row))

    def test_recovery_experiment_changes_one_test_and_exports_fresh_observations(self):
        legacy = cal.MUTANTS[1]
        control = next(m for m in cal.MUTANTS if m.id.startswith("N01"))
        for mutant in (cal.RECOVERY, control):
            path = self.root / mutant.file
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(mutant.target, encoding="utf-8")
        exports = set()

        def runner(cmd, *, cwd, env, **kwargs):
            if cmd[0] != "php":
                Path(cmd[-1]).write_text('{"tests":["fixture"]}', encoding="utf-8")
                return subprocess.CompletedProcess(cmd, 0)
            planted = (cwd / cal.RECOVERY.file).read_text(encoding="utf-8") == cal.RECOVERY.replacement
            excluded = "--exclude-filter" in cmd
            suite = ET.Element("testsuite")
            for witness in [legacy.witness, "Contract.RecoveryTraceTest::testRecorder"] + (
                [] if excluded else [cal.RECOVERY.witness]
            ):
                cls, name = witness.split("::")
                case = ET.SubElement(suite, "testcase", classname=cls, name=name)
                if witness == cal.RECOVERY.witness and planted:
                    ET.SubElement(case, "failure").text = cal.RECOVERY.assertion
            if not excluded:
                trace = Path(env["SYMPLE_ANTT_TRACE"])
                self.assertFalse(trace.exists())
                exports.add(trace)
                trace.write_text(json.dumps([{"planted": planted}]), encoding="utf-8")
            ET.ElementTree(suite).write(cmd[cmd.index("--log-junit") + 1])
            return subprocess.CompletedProcess(cmd, int(planted and not excluded))

        with patch.object(subprocess, "run", side_effect=runner):
            report = cal.run_calibration(self.root, compare_recovery=True)
        self.assertEqual(3, len(exports))
        self.assertTrue(report["comparison"]["added_detection"])
        self.assertEqual([False, True, False],
                         [report["recovery"][name][0]["planted"] for name in ("clean", "mutated", "control")])
        self.assertEqual(1, report["summary"]["caught_faults"])
        self.assertEqual(1, report["summary"]["true_negatives"])
        self.assertEqual(len(cal.MUTANTS) - 2, report["summary"]["inconclusive"])
        self.assertFalse(report["summary"]["passed"])
        self.assertNotIn(str(self.root), json.dumps(report))
