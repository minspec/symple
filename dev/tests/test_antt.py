"""Keep corruption, missing observations and checker errors distinct from proof failures."""
from hashlib import sha256
from pathlib import Path
import sys
import unittest

DEV = Path(__file__).resolve().parents[1]
if str(DEV) not in sys.path:
    sys.path.insert(0, str(DEV))

from testkit.antt import _check_report  # noqa: E402
from testkit.obligations import INPUTS, JOURNAL_HASH, recovery_goals  # noqa: E402


class EvidenceTest(unittest.TestCase):
    def test_red_requires_the_exact_goal_and_type_error(self):
        goal = {"name": "false_credit", "signature": "admitted", "status": "rejected",
                "errors": [{"kind": "TypeMismatch"}]}
        red = {"verdict": "rejected:user", "module": "symple.Observed", "caught": [],
               "trust": {"clean": True}, "holes": {"goals": 0}, "declarations": [goal]}
        expected = ["false_credit"]
        _check_report(red, 1, expected, negative=True)
        for code, patch in [
            (2, {}), (3, {}), (0, {}), (1, {"verdict": "rejected:elaborator-bug"}),
            (1, {"trust": {"clean": False}}), (1, {"caught": ["panic"]}), (1, {"axioms": ["sorry"]}),
            (1, {"declarations": []}), (1, {"declarations": [goal, goal]}),
            (1, {"declarations": [{**goal, "name": "different"}]}),
            (1, {"declarations": [{**goal, "signature": "rejected"}]}),
            (1, {"declarations": [{**goal, "errors": [{"kind": "Parse"}]}]}),
        ]:
            with self.subTest(code=code, patch=patch), self.assertRaises(ValueError):
                _check_report({**red, **patch}, code, expected, negative=True)

    def test_a_green_exit_with_unchecked_claims_is_not_success(self):
        report = {"exit_status": 0, "verdict": "accepted", "caught": [], "trust": {"clean": True},
                  "cache_write_failure": None}
        report["declared"] = {"symple.Observed": ["claim"], "symple.Calibration": ["sound", "complete", "catch_sound"],
                              "symple.Recovery": ["preflight", "same_endpoint", "external_source"]}
        _check_report(report, 0, ["claim"], negative=False)
        with self.assertRaises(ValueError):
            _check_report(report, 0, ["claim", "missing"], negative=False)
        for patch in ({"verdict": "accepted:with-holes"}, {"cache_write_failure": "full"},
                      {"axioms_reached": ["assumption"]}, {"trust": {"clean": False}}):
            with self.subTest(patch=patch), self.assertRaises(ValueError):
                _check_report({**report, **patch}, 0, ["claim"], negative=False)

    def test_encoding_preserves_operations_and_requires_all_independent_inputs(self):
        # Exercise the encoder with synthetic observations. Only the checker
        # decides whether an observed output satisfies recovery.
        rows = []
        for i, (b, s, d) in enumerate(INPUTS, 1):
            before = dict(first="new-a", second=b, source=s, destination=d, journal=JOURNAL_HASH)
            rows.append(dict(id=f"case-{i:02d}", before=before, after=before, applied=False,
                             status="recovered", recovery_pending=False, journal_path=None,
                             rolled_back=[], failed_paths=[], operations=[]))
        original = recovery_goals("clean", rows)
        op = dict(op="writeAtomic", path="a.txt", faulted=False, sha256=sha256(b"old-a").hexdigest())
        rows[2]["operations"] = [op, op]
        changed = recovery_goals("clean", rows)
        self.assertEqual(["clean_03"], [name for name in changed if original[name] != changed[name]])
        self.assertIn("(R.write R.first R.old_a (R.write R.first R.old_a R.stop))", changed["clean_03"])
        for altered in (rows[:-1], [rows[1], *rows[1:]]):
            with self.assertRaises(ValueError):
                recovery_goals("clean", altered)
        for patch in ({"applied": 0}, {"operations": [{**op, "faulted": True}]},
                      {"operations": [{**op, "path": "a.txt) R.stop"}]},
                      {"before": {**rows[0]["before"], "journal": None}}):
            with self.subTest(patch=patch), self.assertRaises((ValueError, KeyError)):
                recovery_goals("clean", [{**rows[0], **patch}, *rows[1:]])
