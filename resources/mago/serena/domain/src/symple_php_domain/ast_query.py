"""Structural AST query bridge across PHP, Twig, and YAML files.

YAML queries execute live in Python via `config_ast` (no PHP needed). PHP and
Twig AST queries delegate to Symple's `nikic/php-parser` and `Twig\\Node`
engine (`vendor/bin/symple ast --format=json`) when project code execution is
authorized, guaranteeing identical AST semantics across REPL, CLI, and Mate.
"""
from __future__ import annotations

import json
from pathlib import Path
import subprocess
from typing import Any

from .config_ast import config_outline, query_yaml_ast
from .freshness import PHP_BINARY, require_project_trust
from .models import IncompleteAnalysisError


def _resolve_symple_binary(root: Path) -> Path:
    composer_path = root / "composer.json"
    bin_dir = "vendor/bin"
    if composer_path.is_file() and not composer_path.is_symlink():
        try:
            composer = json.loads(composer_path.read_text(encoding="utf-8"))
            cfg = composer.get("config")
            if isinstance(cfg, dict):
                if isinstance(cfg.get("bin-dir"), str) and cfg["bin-dir"].strip():
                    bin_dir = cfg["bin-dir"].strip().rstrip("/")
                elif isinstance(cfg.get("vendor-dir"), str) and cfg["vendor-dir"].strip():
                    bin_dir = cfg["vendor-dir"].strip().rstrip("/") + "/bin"
        except (OSError, json.JSONDecodeError, UnicodeError):
            pass

    for candidate in (root / bin_dir / "symple", root / "bin" / "symple"):
        if candidate.is_file():
            resolved = candidate.resolve()
            if resolved.is_relative_to(root):
                return candidate
    raise IncompleteAnalysisError(
        "Symple CLI binary (`vendor/bin/symple`) was not found in the workspace for PHP/Twig AST queries."
    )


def _run_symple_ast(
    workspace_root: Path,
    language: str,
    flags: list[str],
    *,
    trust_project_code: Any = False,
    php_binary: str | None = None,
    timeout: float = 30.0,
) -> dict[str, Any]:
    require_project_trust(trust_project_code)
    root = workspace_root.resolve()
    binary = _resolve_symple_binary(root)
    cmd = [
        php_binary or PHP_BINARY,
        str(binary),
        "ast",
        language,
        "--format=json",
        f"--project-root={root}",
        *flags,
    ]
    try:
        proc = subprocess.run(cmd, cwd=root, capture_output=True, text=True, timeout=timeout)
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise IncompleteAnalysisError(f"AST query subprocess failed: {exc}") from None

    try:
        envelope = json.loads(proc.stdout)
    except json.JSONDecodeError:
        detail = proc.stderr.strip() or proc.stdout.strip() or f"exit {proc.returncode}"
        raise IncompleteAnalysisError(f"Invalid AST query output: {detail}") from None

    if not isinstance(envelope, dict):
        raise IncompleteAnalysisError("AST query returned an unexpected payload.")
    if envelope.get("status") == "failed":
        err_type = envelope.get("error", {}).get("type") if isinstance(envelope.get("error"), dict) else None
        msg = str(envelope.get("summary") or "AST query failed.")
        if err_type == "invalid_input":
            raise ValueError(msg)
        raise IncompleteAnalysisError(msg)
    data = envelope.get("data")
    if not isinstance(data, dict):
        raise IncompleteAnalysisError("AST query returned no data payload.")
    return data


def query_php_ast(
    workspace_root: Path,
    *,
    kind: str = "",
    name: str = "",
    attribute: str = "",
    extends: str = "",
    implements: str = "",
    uses_trait: str = "",
    calls: str = "",
    instantiates: str = "",
    path: str = "",
    limit: int = 50,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    if not isinstance(limit, int) or limit < 1 or limit > 200:
        raise ValueError("AST query limit must be between 1 and 200.")
    flags: list[str] = [f"--limit={limit}"]
    for opt, val in (
        ("--kind", kind),
        ("--name", name),
        ("--attribute", attribute),
        ("--extends", extends),
        ("--implements", implements),
        ("--uses-trait", uses_trait),
        ("--calls", calls),
        ("--instantiates", instantiates),
        ("--path", path),
    ):
        if isinstance(val, str) and val.strip():
            flags.append(f"{opt}={val.strip()}")
    return _run_symple_ast(
        workspace_root,
        "php",
        flags,
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


def query_twig_ast(
    workspace_root: Path,
    *,
    kind: str = "",
    name: str = "",
    path: str = "",
    limit: int = 50,
    trust_project_code: Any = False,
    php_binary: str | None = None,
) -> dict[str, Any]:
    if not isinstance(limit, int) or limit < 1 or limit > 200:
        raise ValueError("AST query limit must be between 1 and 200.")
    flags: list[str] = [f"--limit={limit}"]
    for opt, val in (("--kind", kind), ("--name", name), ("--path", path)):
        if isinstance(val, str) and val.strip():
            flags.append(f"{opt}={val.strip()}")
    return _run_symple_ast(
        workspace_root,
        "twig",
        flags,
        trust_project_code=trust_project_code,
        php_binary=php_binary,
    )


__all__ = ["config_outline", "query_php_ast", "query_twig_ast", "query_yaml_ast"]
