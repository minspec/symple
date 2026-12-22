"""Encode observations as closed AnTT goals. Values never supply source text."""
from __future__ import annotations

from hashlib import sha256
from itertools import product
from typing import Any

from testkit.calibrate import MUTANTS, RECOVERY, judge

JOURNAL = ".symple/mago/.refactor-journals/.refactor-journal-0123456789abcdef.json"
JOURNAL_HASH = "7f81fccdcf519e8444c3e1be50c5673cc7941d7fe549ba098c104ba1fe472097"
PATHS = {"a.txt": "first", "b.txt": "second", "source.txt": "source", "destination.txt": "destination",
         JOURNAL: "log_file"}
ENTRIES = {None: "absent", "old-a": "old_a", "old-b": "old_b", "new-a": "new_a", "new-b": "new_b",
           "template": "template", "external": "external", JOURNAL_HASH: "journal"}
PAYLOADS = {sha256(text.encode()).hexdigest(): name for text, name in ENTRIES.items()
            if text and text != JOURNAL_HASH}
MOVES = (None, "template", "external")
INPUTS = tuple(product(("old-b", "new-b", "external"), MOVES, MOVES))
AXES = (("fault", "negative_control"), ("healthy", "unhealthy"), ("applied", "unapplied"),
        ("attributable", "unrelated", "execution_error", "passed"))
VERDICTS = ("caught_fault", "escaped_fault", "true_negative", "false_positive", "inconclusive")


def require(condition: bool, reason: str) -> None:
    if not condition:
        raise ValueError(reason)


def _bit(value: bool) -> str:
    require(type(value) is bool, "expected boolean")
    return "R.on" if value else "R.off"


def _paths(paths: list[str]) -> str:
    require(isinstance(paths, list), "expected path list")
    tail = "R.none"
    for path in reversed(paths):
        tail = f"(R.add R.{PATHS[path]} {tail})"
    return tail


def _operations(ops: list[dict]) -> str:
    require(isinstance(ops, list), "expected operation list")
    tail = "R.stop"
    for op in reversed(ops):
        method = {"writeAtomic": "write", "remove": "remove", "rename": "rename"}[op["op"]]
        rename = method == "rename"
        fields = {"op", "path", "faulted"} | ({"to"} if rename else set())
        if method == "write":
            fields.add("sha256")
        require(set(op) == fields and op["faulted"] is False, "unexpected or faulted operation")
        target = " R." + PATHS[op["to"]] if rename else ""
        if method == "write":
            target = " R." + PAYLOADS[op["sha256"]]
        tail = f"(R.{method} R.{PATHS[op['path']]}{target} {tail})"
    return tail


def _entries(values: tuple) -> str:
    return " ".join("R." + ENTRIES[x] for x in values)


def _observation(row: dict) -> str:
    state = row["after"]
    fields = ("first", "second", "source", "destination", "journal")
    require(set(state) == set(fields), "unexpected disk shape")
    require(row["journal_path"] in (JOURNAL, None), "unexpected journal path")
    status = row["status"]
    require(status in ("rollback_failed", "recovered"), "unexpected recovery status")
    bits = [_bit(row["applied"]), _bit(row["recovery_pending"]), _bit(row["journal_path"] is not None)]
    disk = _entries(tuple(state[k] for k in fields))
    return (f"(R.saw R.{status} {' '.join(bits)} {_paths(row['rolled_back'])} "
            f"{_paths(row['failed_paths'])} (R.disk {disk}) {_operations(row['operations'])})")


def recovery_goals(label: str, rows: list[dict]) -> dict[str, str]:
    require(label in ("clean", "mutated", "control"), "unknown treatment")
    require(len(rows) == len(INPUTS), f"{label} needs the entire recovery matrix")
    goals = {}
    for n, (inputs, row) in enumerate(zip(INPUTS, rows), 1):
        b, s, d = inputs
        name = f"{label}_{n:02d}"
        require(row["id"] == f"case-{n:02d}" and row["before"] == {
            "first": "new-a", "second": b, "source": s, "destination": d, "journal": JOURNAL_HASH,
        }, f"{name} has a missing, repeated or changed fixture")
        goals[name] = f"Id R.Observation (R.expect {_entries(inputs)}) {_observation(row)}"
    return goals


def _decision(args: tuple, verdict: str) -> str:
    require(len(args) == 4 and all(x in axis for x, axis in zip(args, AXES)) and verdict in VERDICTS,
            "unknown calibration value")
    fields = " ".join("C." + x for x in args)
    return f"Id C.Verdict (C.judge {fields}) C.{verdict}"


def obligations(report: dict[str, Any]) -> tuple[dict, dict]:
    """Return positive goals and deliberately false claims, matched by name."""
    good = {f"decision_{n:02d}": _decision(args, judge(*args)) for n, args in enumerate(product(*AXES))}
    pair, results = report["comparison"], report["results"]
    require([(r["id"], r["kind"], r["suite"]) for r in results] == [(m.id, m.kind, m.suite) for m in MUTANTS],
            "changed calibration population")
    require(pair["paired"] is True and pair["with_trace"] == next(r for r in results if r["id"] == RECOVERY.id)
            and pair["without_trace"]["id"] == RECOVERY.id, "unpaired M15 experiment")
    for i, row in enumerate([pair["without_trace"], *results]):
        fields = tuple(row[k] for k in ("kind", "baseline", "application", "outcome"))
        good[f"trial_{i:02d}"] = _decision(fields, row["verdict"])
        if i:  # The legacy arm is measured with no prescribed outcome.
            good[f"required_{i:02d}"] = f"Id C.Verdict C.{row['verdict']} (C.required C.{row['kind']})"

    data = report["recovery"]
    for label in ("clean", "control"):
        good.update(recovery_goals(label, data[label]))
    red = {"false_credit": _decision(("fault", "healthy", "applied", "execution_error"), "caught_fault")}
    # M15 must isolate the claimed difference. Preserve the real operation
    # list in every proof term, even when the PHP assertion has failed.
    mutated = recovery_goals("mutated", data["mutated"])
    for inputs, clean, trial, name in zip(INPUTS, data["clean"], data["mutated"], mutated):
        challenged = "external" in inputs
        extra = [{"op": "writeAtomic", "path": "a.txt", "faulted": False, "sha256": sha256(content).hexdigest()}
                 for content in (b"old-a", b"new-a")] if challenged else []
        require(trial == {**clean, "operations": extra + clean["operations"]}, f"{name} is not an isolated M15")
        good[name.replace("mutated", "endpoint")] = (
            f"Id R.Observation (R.endpoint (R.expect {_entries(inputs)})) (R.endpoint {_observation(trial)})"
        )
        (red if challenged else good)[name] = mutated[name]
    return good, red


def module(goals: dict[str, str]) -> str:
    imports = "use symple.Calibration as C\nuse symple.Recovery as R\n"
    return imports + "".join(f"\n{name} : {goal}\n{name} = refl\n" for name, goal in goals.items())
