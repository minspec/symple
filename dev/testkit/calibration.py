"""Test-kit fault-witness calibration classifier.

Distinct from Symple's product CalibrationHarness (which judges application
observers), this module calibrates whether Symple's own test contracts catch
deliberately planted defects while keeping healthy controls green.
"""
from __future__ import annotations

from dataclasses import dataclass, field
from typing import Any, Callable

from testkit.ports import ContractVerdict


@dataclass(frozen=True)
class WitnessReport:
    witness_id: str
    classification: str
    expected_violation: str
    observed_violation: str | None = None
    detail: str = ""
    evidence: dict[str, Any] = field(default_factory=dict)


def classify_witness(
    witness_id: str,
    *,
    control: Callable[[], ContractVerdict],
    faulty: Callable[[], ContractVerdict],
    expected_violation: str,
    unaffected: dict[str, Callable[[], ContractVerdict]] | None = None,
) -> WitnessReport:
    """Classify one isolated fault witness into exact calibration outcomes.

    Outcomes:
    - `caught_fault`: healthy control passed, unaffected controls passed, and the
      planted fault failed with the exact expected `violation_code`.
    - `escaped_fault`: the planted fault unexpectedly passed the contract!
    - `unrelated_failure`: the planted fault failed with a different violation or
      an unaffected control regressed.
    - `invalid_control`: the healthy baseline control itself failed.
    - `setup_error`: an unexpected exception interrupted witness execution.
    """
    try:
        control_verdict = control()
    except Exception as exc:  # noqa: BLE001
        return WitnessReport(
            witness_id=witness_id,
            classification="setup_error",
            expected_violation=expected_violation,
            detail=f"Control raised unexpected exception: {exc}",
        )

    if not control_verdict.passed:
        return WitnessReport(
            witness_id=witness_id,
            classification="invalid_control",
            expected_violation=expected_violation,
            observed_violation=control_verdict.violation_code,
            detail=f"Healthy control failed: {control_verdict.detail}",
            evidence=control_verdict.evidence,
        )

    for name, check in (unaffected or {}).items():
        try:
            verdict = check()
        except Exception as exc:  # noqa: BLE001
            return WitnessReport(
                witness_id=witness_id,
                classification="setup_error",
                expected_violation=expected_violation,
                detail=f"Unaffected control {name!r} raised exception: {exc}",
            )
        if not verdict.passed:
            return WitnessReport(
                witness_id=witness_id,
                classification="unrelated_failure",
                expected_violation=expected_violation,
                observed_violation=verdict.violation_code,
                detail=f"Unaffected control {name!r} failed: {verdict.detail}",
                evidence=verdict.evidence,
            )

    try:
        fault_verdict = faulty()
    except Exception as exc:  # noqa: BLE001
        return WitnessReport(
            witness_id=witness_id,
            classification="setup_error",
            expected_violation=expected_violation,
            detail=f"Fault witness raised unexpected exception: {exc}",
        )

    if fault_verdict.passed:
        return WitnessReport(
            witness_id=witness_id,
            classification="escaped_fault",
            expected_violation=expected_violation,
            observed_violation=None,
            detail="Planted fault escaped detection (contract unexpectedly passed).",
            evidence=fault_verdict.evidence,
        )

    if fault_verdict.violation_code == expected_violation:
        return WitnessReport(
            witness_id=witness_id,
            classification="caught_fault",
            expected_violation=expected_violation,
            observed_violation=fault_verdict.violation_code,
            detail=fault_verdict.detail,
            evidence=fault_verdict.evidence,
        )

    return WitnessReport(
        witness_id=witness_id,
        classification="unrelated_failure",
        expected_violation=expected_violation,
        observed_violation=fault_verdict.violation_code,
        detail=(
            f"Planted fault failed with {fault_verdict.violation_code!r} "
            f"instead of expected {expected_violation!r}: {fault_verdict.detail}"
        ),
        evidence=fault_verdict.evidence,
    )
