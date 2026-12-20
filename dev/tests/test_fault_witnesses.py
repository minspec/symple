"""Test-kit fault-witness calibration and multi-adapter stale-binding experience tests."""
from __future__ import annotations

import copy
import json
from pathlib import Path
import sys
import tempfile
import unittest

REPO_ROOT = Path(__file__).resolve().parents[2]
DEV_DIR = REPO_ROOT / "dev"
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))

from conf_graph import load_config_graph  # noqa: E402
from testkit.adapters import (  # noqa: E402
    ControlledReplayBindingAdapter,
    PhpCliBindingAdapter,
    PreparedFixtureWorkspaceControl,
    PythonDomainBindingAdapter,
)
from testkit.calibration import classify_witness  # noqa: E402
from testkit.contracts import (  # noqa: E402
    evaluate_overlay_drift,
    evaluate_stale_binding_experience,
    evaluate_stale_refusal,
    observation_from_probe,
)
from testkit.ports import ContractVerdict  # noqa: E402


class FaultWitnessCalibrationTest(unittest.TestCase):
    def test_stale_binding_experience_across_controlled_and_real_adapters(self):
        scenario = load_config_graph(REPO_ROOT).ref("conf.contracts.stale_binding#scenario")

        # 1. Fast controlled replay peer.
        replay = ControlledReplayBindingAdapter()
        evaluate_stale_binding_experience(replay, replay, scenario).assert_passed()

        # 2. Real filesystem workspace verified through BOTH PythonDomainBindingAdapter AND PhpCliBindingAdapter.
        with tempfile.TemporaryDirectory() as tmp:
            py_workspace = PreparedFixtureWorkspaceControl(Path(tmp) / "py_consumer")
            py_adapter = PythonDomainBindingAdapter(py_workspace.root)
            evaluate_stale_binding_experience(py_adapter, py_workspace, scenario).assert_passed()

            cli_workspace = PreparedFixtureWorkspaceControl(Path(tmp) / "cli_consumer")
            cli_adapter = PhpCliBindingAdapter(cli_workspace.root)
            evaluate_stale_binding_experience(cli_adapter, cli_workspace, scenario).assert_passed()

    def test_stale_binding_fault_witnesses_are_all_caught(self):
        graph = load_config_graph(REPO_ROOT)
        scenario = graph.ref("conf.contracts.stale_binding#scenario")
        witnesses = {
            row["id"]: row
            for row in graph.ref("conf.contracts.calibration#fault_witnesses")
            if row["guarantee"] == "stale_binding_lifecycle"
        }
        self.assertEqual(
            {"stale_success_with_generation", "stale_success_without_generation", "unrelated_transport_error"},
            set(witnesses.keys()),
        )

        def healthy_control() -> ContractVerdict:
            peer = ControlledReplayBindingAdapter()
            return evaluate_stale_binding_experience(peer, peer, scenario)

        def unaffected_control() -> ContractVerdict:
            peer = ControlledReplayBindingAdapter(name="unaffected_peer")
            return evaluate_stale_binding_experience(peer, peer, scenario)

        for witness_id, spec in witnesses.items():
            with self.subTest(witness=witness_id):
                report = classify_witness(
                    witness_id,
                    control=healthy_control,
                    faulty=lambda mode=witness_id: (
                        lambda p: evaluate_stale_binding_experience(p, p, scenario)
                    )(ControlledReplayBindingAdapter(fault_mode=mode)),
                    expected_violation=str(spec["expected_violation"]),
                    unaffected={"unaffected_peer": unaffected_control},
                )
                self.assertEqual(spec["expected_classification"], report.classification, report)
                self.assertEqual(spec["expected_violation"], report.observed_violation, report)

        # Also prove generation reuse after refresh is caught.
        reuse_report = classify_witness(
            "reused_generation",
            control=healthy_control,
            faulty=lambda: (
                lambda p: evaluate_stale_binding_experience(p, p, scenario)
            )(ControlledReplayBindingAdapter(fault_mode="reused_generation")),
            expected_violation="GENERATION_DID_NOT_ADVANCE",
        )
        self.assertEqual("caught_fault", reuse_report.classification, reuse_report)

        # Meta-calibration: prove a naive substring matcher ("preparation" in text) produces escaped_fault!
        def naive_substring_checker(outcome: dict) -> ContractVerdict:
            text = json.dumps(outcome).lower()
            if "preparation" in text or "stale" in text:
                return ContractVerdict(passed=True, detail="Naive substring matched.")
            return ContractVerdict(passed=False, violation_code="STALE_SUCCESS_RETURNED", detail="Rejected.")

        replay_cases = {c["id"]: c for c in graph.ref("conf.contracts.stale_binding#replay_cases")}
        naive_report = classify_witness(
            "meta_naive_substring_escape",
            control=lambda: naive_substring_checker(replay_cases["genuine_stale_refusal"]["outcome"]),
            faulty=lambda: naive_substring_checker(replay_cases["stale_success_with_generation"]["outcome"]),
            expected_violation="STALE_SUCCESS_RETURNED",
        )
        self.assertEqual("escaped_fault", naive_report.classification)

        # Contrast: our real evaluate_stale_refusal catches the exact same replay payload!
        real_report = classify_witness(
            "real_stale_refusal_check",
            control=lambda: evaluate_stale_refusal(observation_from_probe(replay_cases["genuine_stale_refusal"]["outcome"])),
            faulty=lambda: evaluate_stale_refusal(observation_from_probe(replay_cases["stale_success_with_generation"]["outcome"])),
            expected_violation="STALE_SUCCESS_RETURNED",
        )
        self.assertEqual("caught_fault", real_report.classification)

    def test_overlay_drift_fault_witnesses_are_caught(self):
        spec = load_config_graph(REPO_ROOT).ref("conf.contracts.multi_plane#overlay_drift")

        healthy_payload = {
            "planes": list(spec["required_planes"]),
            "assessments": {"plane_drift": {"completeness": "complete"}},
            "findings": [
                {
                    "category": "plane_drift",
                    "target": "route:order_checkout",
                    "message": "Unsaved buffer removed route.",
                    "evidence": {"planes": ["buffer", "disk"], "change": "removed_in_buffer"},
                },
                {
                    "category": "plane_drift",
                    "target": "route:billing_checkout",
                    "message": "Unsaved buffer added route.",
                    "evidence": {"planes": ["buffer", "disk"], "change": "added_in_buffer"},
                },
                {
                    "category": "plane_drift",
                    "target": "route:order_checkout",
                    "message": "Compiled router is stale.",
                    "evidence": {"planes": ["buffer", "compiled"], "change": "stale_in_compiled"},
                },
                {
                    "category": "plane_drift",
                    "target": "route:order_checkout",
                    "message": "Runtime observation is stale.",
                    "evidence": {"planes": ["buffer", "runtime"], "change": "stale_in_runtime"},
                },
                {
                    "category": "broken_reference",
                    "target": "template:order/nav.html.twig",
                    "message": "Template references removed route.",
                    "evidence": {"missing_target": "route:order_checkout"},
                },
            ],
        }

        # Non-brittleness control: completely rewording prose messages must STILL pass!
        reworded = copy.deepcopy(healthy_payload)
        for item in reworded["findings"]:
            item["message"] = "Harmless reworded prose with no keywords."
        evaluate_overlay_drift(reworded, spec).assert_passed()

        # Fault 1: keep nested assessments intact but empty public findings -> caught_fault.
        emptied = copy.deepcopy(healthy_payload)
        emptied["findings"] = []
        r1 = classify_witness(
            "empty_overlay_findings",
            control=lambda: evaluate_overlay_drift(healthy_payload, spec),
            faulty=lambda: evaluate_overlay_drift(emptied, spec),
            expected_violation="MISSING_OVERLAY_FINDING",
            unaffected={"reworded_prose": lambda: evaluate_overlay_drift(reworded, spec)},
        )
        self.assertEqual("caught_fault", r1.classification, r1)

        # Fault 2: preserve prose words while swapping target/planes -> caught_fault.
        swapped = copy.deepcopy(healthy_payload)
        swapped["findings"][0]["target"] = "route:wrong_target"
        r2 = classify_witness(
            "swapped_overlay_target",
            control=lambda: evaluate_overlay_drift(healthy_payload, spec),
            faulty=lambda: evaluate_overlay_drift(swapped, spec),
            expected_violation="WRONG_OVERLAY_TARGET_OR_PLANES",
            unaffected={"reworded_prose": lambda: evaluate_overlay_drift(reworded, spec)},
        )
        self.assertEqual("caught_fault", r2.classification, r2)


if __name__ == "__main__":
    unittest.main()
