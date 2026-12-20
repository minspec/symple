"""Independent behavioral contracts driven by dev/conf/contracts/*.yml.

Hard boundary: this module MUST NEVER import production resolvers (`symple_php_domain`)
or concrete transport adapters (`dev.testkit.adapters`) so expectations stay independent
of the implementation being judged.
"""
from __future__ import annotations

from pathlib import Path
import sys
from typing import Any

DEV_DIR = Path(__file__).resolve().parents[1]
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))

from conf_graph import load_config_graph  # noqa: E402
from testkit.ports import (  # noqa: E402
    BindingLookupPort,
    BindingObservation,
    ContractVerdict,
    ResolutionObservation,
    WorkspaceControlPort,
)


def _stale_reason_tokens(custom_tokens: tuple[str, ...] | None = None) -> tuple[str, ...]:
    if custom_tokens is not None:
        return custom_tokens
    tokens = load_config_graph().ref("conf.contracts.stale_binding#scenario.stale_reason_tokens")
    return tuple(str(t).lower() for t in tokens)


def observation_from_probe(outcome: dict[str, Any], *, adapter: str = "probe") -> BindingObservation:
    """Convert a structured probe dictionary into a typed BindingObservation."""
    if not isinstance(outcome, dict):
        return BindingObservation(
            raised=False,
            error=f"Malformed probe outcome: {outcome!r}",
            raw=outcome,
            adapter=adapter,
        )
    raised = bool(outcome.get("raised"))
    val = outcome.get("value")
    if isinstance(val, dict):
        resolved_class = val.get("resolved_class")
        found = val.get("found")
        complete = val.get("complete")
        generation = val.get("preparation_generation")
    else:
        resolved_class = None
        found = None
        complete = None
        generation = None
    return BindingObservation(
        raised=raised,
        resolved_class=resolved_class if isinstance(resolved_class, str) else None,
        found=found if isinstance(found, bool) else None,
        complete=complete if isinstance(complete, bool) else None,
        preparation_generation=generation if isinstance(generation, str) else None,
        exception_type=str(outcome["exception_type"]) if outcome.get("exception_type") else None,
        error=str(outcome["error"]) if outcome.get("error") is not None else None,
        raw=outcome,
        adapter=adapter,
    )


def evaluate_stale_refusal(
    observation: BindingObservation,
    *,
    reason_tokens: tuple[str, ...] | None = None,
) -> ContractVerdict:
    """Judge whether an observation represents a genuine stale-preparation refusal.

    Rejects:
    - Any successful reply (`raised is False`), even when the JSON payload contains
      keys such as `preparation_generation`.
    - Any unrelated failure (e.g., transport/connection error) whose error message
      does not identify stale preparation.
    """
    if not isinstance(observation, BindingObservation):
        return ContractVerdict(
            passed=False,
            violation_code="MALFORMED_OBSERVATION",
            detail="Stale-refusal check requires a BindingObservation.",
            evidence={"observation": repr(observation)},
        )
    if observation.raised is not True:
        return ContractVerdict(
            passed=False,
            violation_code="STALE_SUCCESS_RETURNED",
            detail="Expected stale-preparation refusal exception, got successful reply.",
            evidence={
                "adapter": observation.adapter,
                "resolved_class": observation.resolved_class,
                "preparation_generation": observation.preparation_generation,
                "raw": observation.raw,
            },
        )
    error_text = str(observation.error or "")
    low = error_text.lower()
    tokens = _stale_reason_tokens(reason_tokens)
    if not any(token in low for token in tokens):
        return ContractVerdict(
            passed=False,
            violation_code="UNRELATED_ERROR_NOT_STALE",
            detail="Expected stale-preparation reason in refusal error, got unrelated failure.",
            evidence={
                "adapter": observation.adapter,
                "exception_type": observation.exception_type,
                "error": error_text,
                "expected_tokens": list(tokens),
            },
        )
    return ContractVerdict(
        passed=True,
        detail="Observed genuine stale-preparation refusal.",
        evidence={"adapter": observation.adapter, "exception_type": observation.exception_type},
    )


def evaluate_stale_binding_experience(
    binding_port: BindingLookupPort,
    workspace_port: WorkspaceControlPort,
    scenario: dict[str, Any] | None = None,
) -> ContractVerdict:
    """Run the four-moment stale-binding experience through ports alone.

    1. Prepare with binding A -> resolves A with generation G1; unaffected binding resolves.
    2. Mutate config to B without refresh -> independent read confirms B; lookup MUST refuse stale.
    3. Refresh preparation -> generation G2 != G1; lookup resolves B with G2.
    4. Unaffected control binding still resolves cleanly under G2.
    """
    spec = scenario or load_config_graph().ref("conf.contracts.stale_binding#scenario")
    iface = str(spec["interface_id"])
    initial = str(spec["initial_binding"])
    updated = str(spec["updated_binding"])
    unaffected_iface = str(spec["unaffected_interface"])
    unaffected_concrete = str(spec["unaffected_binding"])
    tokens = tuple(str(t).lower() for t in spec.get("stale_reason_tokens", ("stale", "prepare", "preparation")))

    # Moment 1: Prepare with A.
    workspace_port.set_binding(iface, initial)
    workspace_port.set_binding(unaffected_iface, unaffected_concrete)
    gen_1 = workspace_port.prepare()
    if not gen_1:
        return ContractVerdict(
            passed=False,
            violation_code="MISSING_GENERATION",
            detail="Initial preparation returned an empty generation token.",
            evidence={"adapter": binding_port.name},
        )
    obs_initial = binding_port.resolve_binding(iface)
    if obs_initial.raised or obs_initial.resolved_class != initial:
        return ContractVerdict(
            passed=False,
            violation_code="INITIAL_BINDING_MISMATCH",
            detail=f"Expected initial binding {initial}, got {obs_initial!r}",
            evidence={"adapter": binding_port.name, "expected": initial, "observed": obs_initial.resolved_class},
        )
    if obs_initial.preparation_generation and obs_initial.preparation_generation != gen_1:
        return ContractVerdict(
            passed=False,
            violation_code="GENERATION_MISMATCH",
            detail="Initial lookup generation did not match prepared generation G1.",
            evidence={"expected": gen_1, "observed": obs_initial.preparation_generation},
        )
    obs_unaffected_1 = binding_port.resolve_binding(unaffected_iface)
    if obs_unaffected_1.raised or obs_unaffected_1.resolved_class != unaffected_concrete:
        return ContractVerdict(
            passed=False,
            violation_code="UNAFFECTED_CONTROL_FAILED",
            detail="Unaffected binding failed during initial prepared control.",
            evidence={"expected": unaffected_concrete, "observed": obs_unaffected_1.resolved_class},
        )

    # Moment 2: Mutate binding from A to B without refresh.
    workspace_port.set_binding(iface, updated)
    confirmed = workspace_port.configured_binding(iface)
    if confirmed != updated:
        return ContractVerdict(
            passed=False,
            violation_code="WORKSPACE_EDIT_NOT_OBSERVED",
            detail="Workspace did not reflect mutated binding B before stale lookup.",
            evidence={"expected": updated, "observed": confirmed},
        )
    stale_obs = binding_port.resolve_binding(iface)
    stale_verdict = evaluate_stale_refusal(stale_obs, reason_tokens=tokens)
    if not stale_verdict.passed:
        return stale_verdict

    # Moment 3: Refresh preparation -> G2 != G1 and binding resolves to B.
    gen_2 = workspace_port.prepare()
    if not gen_2 or gen_2 == gen_1:
        return ContractVerdict(
            passed=False,
            violation_code="GENERATION_DID_NOT_ADVANCE",
            detail="Refreshing preparation after config edit did not produce a distinct generation G2.",
            evidence={"gen_1": gen_1, "gen_2": gen_2, "adapter": binding_port.name},
        )
    obs_updated = binding_port.resolve_binding(iface)
    if obs_updated.raised or obs_updated.resolved_class != updated:
        return ContractVerdict(
            passed=False,
            violation_code="REFRESHED_BINDING_MISMATCH",
            detail=f"Expected refreshed binding {updated}, got {obs_updated!r}",
            evidence={"adapter": binding_port.name, "expected": updated, "observed": obs_updated.resolved_class},
        )
    if obs_updated.preparation_generation and obs_updated.preparation_generation != gen_2:
        return ContractVerdict(
            passed=False,
            violation_code="REFRESHED_GENERATION_MISMATCH",
            detail="Refreshed lookup returned a generation different from G2.",
            evidence={"expected": gen_2, "observed": obs_updated.preparation_generation},
        )

    # Moment 4: Unaffected binding remains healthy after refresh.
    obs_unaffected_2 = binding_port.resolve_binding(unaffected_iface)
    if obs_unaffected_2.raised or obs_unaffected_2.resolved_class != unaffected_concrete:
        return ContractVerdict(
            passed=False,
            violation_code="UNAFFECTED_CONTROL_REGRESSED",
            detail="Unaffected binding regressed after preparation refresh.",
            evidence={"expected": unaffected_concrete, "observed": obs_unaffected_2.resolved_class},
        )

    return ContractVerdict(
        passed=True,
        detail="Stale-binding experience verified across prepare, edit/refusal, refresh, and control.",
        evidence={"adapter": binding_port.name, "gen_1": gen_1, "gen_2": gen_2},
    )


def evaluate_resolution_observation(
    case: dict[str, Any],
    observation: ResolutionObservation,
    *,
    surface_contract: dict[str, Any] | None = None,
) -> ContractVerdict:
    """Independently judge a resolution observation against dev/conf/contracts/resolution.yml."""
    expected_primary = str(case["expected_primary"])
    expected_candidates = tuple(str(c) for c in case["expected_candidates"])
    expected_related = tuple(str(r) for r in case["expected_related"])
    is_collision = len(expected_candidates) > 1

    if surface_contract is None:
        surfaces = load_config_graph().ref("conf.contracts.resolution#surfaces")
        surface_contract = surfaces.get(observation.surface, {})

    if observation.surface == "workspace_model" and is_collision:
        if observation.status != "ambiguous" or observation.primary_id is not None:
            return ContractVerdict(
                passed=False,
                violation_code="SILENT_TIE_BREAK_IN_WORKSPACE_MODEL",
                detail="WorkspaceModel::resolve must never silently tie-break a collision.",
                evidence={"case": case["id"], "status": observation.status, "primary": observation.primary_id},
            )
        if set(observation.candidates) != set(expected_candidates):
            return ContractVerdict(
                passed=False,
                violation_code="CANDIDATE_SET_MISMATCH",
                detail="WorkspaceModel candidates did not match expected colliding nodes.",
                evidence={"expected": list(expected_candidates), "observed": list(observation.candidates)},
            )
        return ContractVerdict(passed=True, detail="WorkspaceModel reported explicit ambiguity.")

    if not observation.found:
        return ContractVerdict(
            passed=False,
            violation_code="RESOLUTION_NOT_FOUND",
            detail=f"Surface {observation.surface} failed to find target for {case['id']}.",
            evidence={"case": case["id"], "surface": observation.surface},
        )
    if observation.primary_id != expected_primary:
        return ContractVerdict(
            passed=False,
            violation_code="WRONG_PRIMARY_RESOLUTION",
            detail=f"Surface {observation.surface} chose {observation.primary_id!r}, expected {expected_primary!r}.",
            evidence={"case": case["id"], "surface": observation.surface, "expected": expected_primary, "observed": observation.primary_id},
        )
    if observation.ambiguous is not is_collision:
        return ContractVerdict(
            passed=False,
            violation_code="WRONG_AMBIGUITY_FLAG",
            detail=f"Surface {observation.surface} reported ambiguous={observation.ambiguous!r}, expected {is_collision!r}.",
            evidence={"case": case["id"], "surface": observation.surface},
        )
    if observation.candidates != expected_candidates:
        return ContractVerdict(
            passed=False,
            violation_code="WRONG_CANDIDATES_ORDER",
            detail=f"Surface {observation.surface} candidates diverged from authoritative priority.",
            evidence={"expected": list(expected_candidates), "observed": list(observation.candidates)},
        )
    if observation.related != expected_related:
        return ContractVerdict(
            passed=False,
            violation_code="WRONG_RELATED_LIST",
            detail=f"Surface {observation.surface} related list diverged from authoritative priority.",
            evidence={"expected": list(expected_related), "observed": list(observation.related)},
        )
    return ContractVerdict(passed=True, detail=f"Surface {observation.surface} satisfied resolution contract.")


def evaluate_overlay_drift(
    payload: dict[str, Any],
    spec: dict[str, Any] | None = None,
) -> ContractVerdict:
    """Independently judge structured multi-plane overlay findings without prose heuristics."""
    overlay_spec = spec or load_config_graph().ref("conf.contracts.multi_plane#overlay_drift")
    findings = payload.get("findings")
    if not isinstance(findings, list) or not findings:
        return ContractVerdict(
            passed=False,
            violation_code="MISSING_OVERLAY_FINDING",
            detail="Overlay payload contains no structured public findings.",
            evidence={"findings_count": 0 if isinstance(findings, list) else None},
        )

    for expected in overlay_spec["expected_findings"]:
        category = str(expected["category"])
        target = str(expected["target"])
        expected_planes = expected.get("planes")
        expected_change = expected.get("change")
        expected_missing = expected.get("missing_target")

        same_category = [f for f in findings if isinstance(f, dict) and f.get("category") == category]
        if not same_category:
            return ContractVerdict(
                passed=False,
                violation_code="MISSING_OVERLAY_FINDING",
                detail=f"Overlay payload missing any finding in category {category!r}.",
                evidence={"expected": expected},
            )

        matched = False
        for item in same_category:
            if item.get("target") != target:
                continue
            evidence = item.get("evidence") if isinstance(item.get("evidence"), dict) else {}
            if expected_planes is not None:
                actual_planes = evidence.get("planes")
                if not isinstance(actual_planes, list) or not all(p in actual_planes for p in expected_planes):
                    continue
            if expected_change is not None and evidence.get("change") != expected_change:
                continue
            if expected_missing is not None and evidence.get("missing_target") != expected_missing:
                continue
            matched = True
            break

        if not matched:
            return ContractVerdict(
                passed=False,
                violation_code="WRONG_OVERLAY_TARGET_OR_PLANES",
                detail=f"No structured finding matched target={target!r}, planes={expected_planes!r}, change={expected_change!r}.",
                evidence={"expected": expected, "category_findings": same_category},
            )

    return ContractVerdict(passed=True, detail="All structured overlay drift findings verified.")
