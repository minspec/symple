"""Run the calibration experiment, then check its closed claims in fresh projects."""
from __future__ import annotations

from hashlib import sha256
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time

from conf_graph import load_config_graph
from testkit.calibrate import ROOT, run_calibration
from testkit.obligations import module, obligations, require


def _save(path: Path, value: dict) -> None:
    path.write_text(json.dumps(value, indent=2) + "\n", encoding="utf-8")


def _check_report(report: dict, code: int, expected: list[str], *, negative: bool) -> None:
    require(not report["caught"] and not report.get("axioms_reached") and not report.get("axioms")
            and report["trust"]["clean"] is True, "checker reported assumptions or internal errors")
    require(bool(expected), "empty proof population")
    if not negative:
        require(code == 0 and report["verdict"] == "accepted" and report["exit_status"] == 0
                and not report["cache_write_failure"], "the specification or positive obligations failed")
        names = report["declared"]
        require(names["symple.Observed"] == expected, "missing or unexpected observed claims")
        require({"sound", "complete", "catch_sound"} <= set(names["symple.Calibration"])
                and {"preflight", "external_source", "same_endpoint"} <= set(names["symple.Recovery"]),
                "missing specification proofs")
        return
    require(code == 1 and report["verdict"] == "rejected:user" and report["module"] == "symple.Observed"
            and report["holes"]["goals"] == 0, "invalid red control")
    decls = report["declarations"]
    require(len(decls) == len(expected) and [d["name"] for d in decls] == expected,
            "the rejected declarations do not match the challenge")
    for d in decls:
        require(d["signature"] == "admitted" and d["status"] == "rejected"
                and [e["kind"] for e in d["errors"]] == ["TypeMismatch"],
                f"wrong reason for rejection of {d['name']}")


def _prove(folder: Path, tools: dict, goals: dict, *, negative: bool) -> dict:
    start = time.monotonic()
    dest = folder / ("red" if negative else "green")
    shutil.copytree(ROOT / "dev/antt", dest)
    with (dest / "src/Lib.antt").open("a", encoding="utf-8") as root:
        root.write("mod Observed\n")
    (dest / "src/Observed.antt").write_text(module(goals), encoding="utf-8")
    with tempfile.TemporaryDirectory(prefix="symple-proof-") as cache:
        args = ["--no-cache", "src/Observed.antt"] if negative else ["--declared", "src"]
        run = subprocess.run([tools["antt"], "report", *args], cwd=dest, capture_output=True,
                             env={**os.environ, "ANTT_CACHE_DIR": cache}, timeout=120)
        (dest / "checker.json").write_bytes(run.stdout)
        if run.stderr:
            print(run.stderr.decode(errors="replace")[-1500:], file=sys.stderr)
        report = json.loads(run.stdout)
        try:
            _check_report(report, run.returncode, list(goals), negative=negative)
        except (KeyError, ValueError):
            print(f"{dest.name}: exit {run.returncode}, {report.get('verdict')}, trust {report.get('trust')}")
            for group in report.get("modules", []):
                if group["verdict"] != "accepted":
                    print(group["name"], str(group.get("declaration_reports"))[:900])
            for decl in report.get("declarations", [])[:2]:
                print(decl.get("name"), decl.get("status"), str(decl.get("errors"))[:650])
            raise
        if not negative:
            # Require the actual generated module in the fresh object set.
            core = subprocess.run([tools["antt-core"], "--kernel", "both", "--show",
                                   "symple.Observed.clean_03", cache], cwd=dest, capture_output=True, timeout=120)
            (dest / "kernels.txt").write_bytes(core.stdout + core.stderr)
            require(core.returncode == 0, "core replay failed: " + core.stderr.decode(errors="replace")[-750:])
    return {"claims": len(goals), "verdict": report["verdict"], "seconds": round(time.monotonic() - start, 3),
            "kernel_build": report["antt"]["kernel_build"]}


def run() -> int:
    """Keep each run self-contained, including incomplete runs and their raw evidence."""
    start = time.monotonic()
    tools = {name: shutil.which(name) for name in ("antt", "antt-core")}
    if not all(tools.values()):
        print("Install both antt and antt-core as described in docs/TESTING.md.", file=sys.stderr)
        return 2
    root = ROOT / "out/antt"
    root.mkdir(parents=True, exist_ok=True)
    folder = Path(tempfile.mkdtemp(prefix="run-", dir=root))
    print(f"AnTT evidence in {folder.relative_to(ROOT)}", flush=True)
    result = {
        "schema": 1, "passed": False,
        "commit": subprocess.check_output(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True).strip(),
        "head": os.environ.get("SYMPLE_HEAD") or None,
        "expected_revision": load_config_graph().data("conf.deps.pins")["tool_versions"]["antt"]["revision"],
        "binary_sha256": {name: sha256(Path(path).read_bytes()).hexdigest() for name, path in tools.items()},
        "python": sys.version.split()[0],
        "php": subprocess.check_output(["php", "-r", "echo PHP_VERSION;"], text=True),
    }
    try:
        report = run_calibration(compare_recovery=True)
        _save(folder / "calibration.json", report)
        result["calibration"] = report["summary"]
        result["calibration_seconds"] = round(time.monotonic() - start, 3)
        for row in report["results"]:
            print(row["id"], row["verdict"], row["outcome"], row["mode"], row["errors"], row["failed_tests"])
        pair = report["comparison"]
        result["comparison"] = {key: pair[key] for key in ("paired", "added_detection")}
        print("M15 without trace", pair["without_trace"]["verdict"], "with trace", pair["with_trace"]["verdict"])
        good, red = obligations(report)
        result["positive"] = _prove(folder, tools, good, negative=False)
        result["negative"] = _prove(folder, tools, red, negative=True)
        require(result["positive"]["kernel_build"] == result["negative"]["kernel_build"], "checker changed")
        result["passed"] = report["summary"]["passed"]
    finally:
        result["seconds"] = round(time.monotonic() - start, 3)
        _save(folder / "result.json", result)
        print(json.dumps(result, indent=2), flush=True)
    return 0 if result["passed"] else 1
