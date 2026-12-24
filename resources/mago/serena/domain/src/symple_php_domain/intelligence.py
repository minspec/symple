"""Whole-application intelligence & cross-layer refactoring bridge.

Delegates to Symple's authoritative PHP engines (`vendor/bin/symple intel` and
`vendor/bin/symple refactor`) when project code execution is authorized,
guaranteeing identical results across Serena REPL (`s.intel`), CLI, and Mate.
"""
from __future__ import annotations

import json
from pathlib import Path
import subprocess
from typing import Any, Sequence

from .ast_query import _resolve_symple_binary
from .freshness import PHP_BINARY, require_project_trust
from .models import IncompleteAnalysisError


def _run_symple_command(
    workspace_root: Path,
    command: str,
    args: list[str],
    *,
    trust_project_code: Any = False,
    php_binary: str | None = None,
    timeout: float = 60.0,
) -> dict[str, Any]:
    require_project_trust(trust_project_code)
    root = workspace_root.resolve()
    binary = _resolve_symple_binary(root)
    cmd = [
        php_binary or PHP_BINARY,
        str(binary),
        command,
        *args,
        "--trust-project-code",
        "--format=json",
        f"--project-root={root}",
    ]
    try:
        proc = subprocess.run(cmd, cwd=root, capture_output=True, text=True, timeout=timeout)
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise IncompleteAnalysisError(f"Symple {command} subprocess failed: {exc}") from None

    try:
        envelope = json.loads(proc.stdout)
    except json.JSONDecodeError:
        detail = proc.stderr.strip() or proc.stdout.strip() or f"exit {proc.returncode}"
        raise IncompleteAnalysisError(f"Invalid Symple {command} output: {detail}") from None

    if not isinstance(envelope, dict):
        raise IncompleteAnalysisError(f"Symple {command} returned an unexpected payload.")
    if envelope.get("status") == "failed":
        err_type = envelope.get("error", {}).get("type") if isinstance(envelope.get("error"), dict) else None
        msg = str(envelope.get("summary") or f"Symple {command} failed.")
        if err_type == "invalid_input":
            raise ValueError(msg)
        raise IncompleteAnalysisError(msg)

    data = envelope.get("data")
    if not isinstance(data, dict):
        raise IncompleteAnalysisError(f"Symple {command} returned no data payload.")
    return data


def intel_briefing(
    workspace_root: Path,
    *,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    return _run_symple_command(
        workspace_root,
        "intel",
        ["briefing"],
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


def intel_anomalies(
    workspace_root: Path,
    *,
    severity: str = "",
    category: str = "",
    limit: int = 50,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    if not isinstance(limit, int) or limit < 1 or limit > 200:
        raise ValueError("Anomalies limit must be an integer between 1 and 200.")
    args = ["anomalies", f"--limit={limit}"]
    if isinstance(severity, str) and severity.strip():
        args.append(f"--severity={severity.strip()}")
    if isinstance(category, str) and category.strip():
        args.append(f"--category={category.strip()}")
    return _run_symple_command(
        workspace_root,
        "intel",
        args,
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


def intel_domains(
    workspace_root: Path,
    *,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    return _run_symple_command(
        workspace_root,
        "intel",
        ["domains"],
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


def intel_trace(
    workspace_root: Path,
    query: str,
    *,
    depth: int = 6,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    if not isinstance(query, str) or not query.strip():
        raise ValueError("Trace query must be a non-empty semantic node ID or name.")
    if not isinstance(depth, int) or depth < 1 or depth > 6:
        raise ValueError("Trace depth must be an integer between 1 and 6.")
    return _run_symple_command(
        workspace_root,
        "intel",
        ["trace", query.strip(), f"--depth={depth}"],
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


def intel_simulate(
    workspace_root: Path,
    targets: str | Sequence[str],
    *,
    depth: int = 3,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    if isinstance(targets, str):
        joined = targets.strip()
    else:
        joined = ",".join(str(item).strip() for item in targets if str(item).strip())
    if not joined:
        raise ValueError("Simulate requires at least one semantic node ID or project-relative file path.")
    if not isinstance(depth, int) or depth < 1 or depth > 6:
        raise ValueError("Simulate depth must be an integer between 1 and 6.")
    return _run_symple_command(
        workspace_root,
        "intel",
        ["simulate", f"--targets={joined}", f"--depth={depth}"],
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


def intel_evolution(
    workspace_root: Path,
    *,
    limit: int = 10,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    if not isinstance(limit, int) or limit < 1 or limit > 100:
        raise ValueError("Evolution limit must be an integer between 1 and 100.")
    return _run_symple_command(
        workspace_root,
        "intel",
        ["evolution", f"--limit={limit}"],
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


def intel_invariants(
    workspace_root: Path,
    *,
    check: bool = False,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    args = ["invariants"]
    if check:
        args.append("--check")
    return _run_symple_command(
        workspace_root,
        "intel",
        args,
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


def _validate_buffers(buffers: dict[str, str] | None) -> str | None:
    if buffers is None:
        return None
    if not isinstance(buffers, dict):
        raise ValueError("Buffers must be a mapping of project-relative paths to string contents.")
    cleaned: dict[str, str] = {}
    for raw_path, content in buffers.items():
        if not isinstance(raw_path, str) or not raw_path.strip():
            raise ValueError("Each buffer path must be a non-empty string.")
        if not isinstance(content, str):
            raise ValueError(f"Buffer content for {raw_path!r} must be a string.")
        norm = raw_path.strip().replace("\\", "/")
        if norm.startswith("/") or ".." in norm.split("/") or "\x00" in norm:
            raise ValueError(f"Buffer path must stay inside the project root: {raw_path!r}")
        cleaned[norm] = content
    return json.dumps(cleaned, separators=(",", ":"))


def intel_capabilities(
    workspace_root: Path,
    *,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    return _run_symple_command(
        workspace_root, "intel", ["capabilities"], trust_project_code=trust_project_code, php_binary=php_binary,
    )


def intel_impact(
    workspace_root: Path,
    query: str,
    *,
    depth: int = 3,
    buffers: dict[str, str] | None = None,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    require_project_trust(trust_project_code)
    if not isinstance(query, str) or not query.strip() or query.strip().startswith("-"):
        raise ValueError("Impact requires a node ID or name.")
    if type(depth) is not int or not 1 <= depth <= 6:
        raise ValueError("Impact depth must be an integer between 1 and 6.")
    args = ["impact", query.strip(), f"--depth={depth}"]
    encoded = _validate_buffers(buffers)
    if encoded is not None:
        args.append(f"--buffers={encoded}")
    return _run_symple_command(
        workspace_root, "intel", args, trust_project_code=trust_project_code, php_binary=php_binary,
    )


def intel_overlay(
    workspace_root: Path,
    *,
    buffers: dict[str, str] | None = None,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    require_project_trust(trust_project_code)
    encoded = _validate_buffers(buffers)
    args = ["overlay"]
    if encoded is not None:
        args.append(f"--buffers={encoded}")
    return _run_symple_command(
        workspace_root,
        "intel",
        args,
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


def intel_drift(
    workspace_root: Path,
    *,
    buffers: dict[str, str] | None = None,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    require_project_trust(trust_project_code)
    encoded = _validate_buffers(buffers)
    args = ["drift"]
    if encoded is not None:
        args.append(f"--buffers={encoded}")
    return _run_symple_command(
        workspace_root,
        "intel",
        args,
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


def intel_calibrate(
    workspace_root: Path,
    *,
    buffers: dict[str, str] | None = None,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    require_project_trust(trust_project_code)
    encoded = _validate_buffers(buffers)
    args = ["calibrate"]
    if encoded is not None:
        args.append(f"--buffers={encoded}")
    return _run_symple_command(
        workspace_root,
        "intel",
        args,
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


def refactor_cross_layer(
    workspace_root: Path,
    action: str,
    old_value: str,
    new_value: str,
    *,
    apply: bool = False,
    acknowledge_dynamic: bool = False,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    require_project_trust(trust_project_code)
    args = [action.strip(), old_value.strip(), new_value.strip()]
    if any(not item or item.startswith("-") for item in args):
        raise ValueError("A planner action and two non-option values are required.")
    if apply:
        args.append("--apply")
    if acknowledge_dynamic:
        args.append("--acknowledge-dynamic")
    return _run_symple_command(
        workspace_root,
        "refactor",
        args,
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


__all__ = [
    "intel_anomalies",
    "intel_briefing",
    "intel_calibrate",
    "intel_capabilities",
    "intel_impact",
    "intel_domains",
    "intel_drift",
    "intel_evolution",
    "intel_invariants",
    "intel_overlay",
    "intel_simulate",
    "intel_trace",
    "refactor_cross_layer",
]
