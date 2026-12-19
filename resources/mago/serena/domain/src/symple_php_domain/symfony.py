"""Symfony Language Tools saved-file diagnostics provider.

Executes the pinned `symfony-lsp check --format=json` checker, translates
UTF-16 coordinates to Python code-point positions against the exact saved file
snapshot, and preserves incomplete/unavailable status without ever presenting
incomplete coverage as clean.
"""
from __future__ import annotations

import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
from typing import Any

from .freshness import require_project_trust
from .models import (
    Diagnostic,
    IncompleteAnalysisError,
    ProviderStatus,
    severity_from_name,
)
from .positions import convert_range_utf16_to_codepoint


SYMFONY_LSP_BINARY_DEFAULT = "symfony-lsp"
EXIT_SUCCESS = 0
EXIT_DIAGNOSTICS = 10
EXIT_INVOCATION = 11
EXIT_OPERATIONAL = 12


def _strip_leading_dot_slash(path: str) -> str:
    normalized = path.replace("\\", "/")
    while normalized.startswith("./"):
        normalized = normalized[2:]
    return normalized


def normalize_relative_path(workspace_root: Path, relative_path: str) -> tuple[str, Path]:
    if not isinstance(relative_path, str) or not relative_path or relative_path.startswith("/") or "\\" in relative_path:
        raise ValueError(f"Expected a workspace-relative POSIX path, got: {relative_path!r}")
    root = workspace_root.resolve()
    target = (root / relative_path).resolve()
    if not target.is_relative_to(root) or not target.is_file():
        raise ValueError(f"File does not exist inside workspace: {relative_path!r}")
    return target.relative_to(root).as_posix(), target


def is_symfony_workspace(workspace_root: Path) -> bool:
    """Detect whether the workspace contains a Symfony application."""
    root = workspace_root.resolve()
    if (root / ".symfony-lsp.json").is_file():
        return True
    if (root / "config/bundles.php").is_file() and (root / "bin/console").is_file():
        return True
    composer_path = root / "composer.json"
    if composer_path.is_file() and not composer_path.is_symlink():
        try:
            manifest = json.loads(composer_path.read_text(encoding="utf-8"))
        except (OSError, UnicodeError, json.JSONDecodeError):
            return False
        if isinstance(manifest, dict):
            for section in ("require", "require-dev"):
                packages = manifest.get(section)
                if isinstance(packages, dict) and "symfony/framework-bundle" in packages:
                    return True
    return False


class SymfonyDiagnosticsProvider:
    """Run Symfony Language Tools against saved workspace files with strict completeness checks."""

    def __init__(self, binary: str | None = None, *, timeout: float = 120.0) -> None:
        self._binary = binary
        self._timeout = timeout

    def _resolve_binary(self) -> str | None:
        configured = self._binary if self._binary is not None else os.environ.get("SYMFONY_LSP_BINARY", SYMFONY_LSP_BINARY_DEFAULT)
        if not configured:
            return None
        if "/" in configured:
            candidate = Path(configured)
            return str(candidate) if candidate.is_file() and os.access(candidate, os.X_OK) else None
        return shutil.which(configured)

    def check_availability(self, workspace_root: Path) -> ProviderStatus:
        if not is_symfony_workspace(workspace_root):
            return ProviderStatus(
                provider="symfony",
                state="not_applicable",
                complete=True,
                reason="No Symfony application detected in workspace.",
            )
        resolved = self._resolve_binary()
        if resolved is None:
            return ProviderStatus(
                provider="symfony",
                state="unavailable",
                complete=False,
                reason="Symfony Language Tools binary (symfony-lsp) is unavailable.",
            )
        try:
            proc = subprocess.run(
                [resolved, "--version"],
                capture_output=True,
                text=True,
                timeout=15,
            )
        except (OSError, subprocess.TimeoutExpired) as error:
            return ProviderStatus(
                provider="symfony",
                state="unavailable",
                complete=False,
                reason=f"Unable to execute symfony-lsp: {error}",
            )
        if proc.returncode != 0:
            return ProviderStatus(
                provider="symfony",
                state="unavailable",
                complete=False,
                reason=f"symfony-lsp --version exited with status {proc.returncode}.",
            )
        return ProviderStatus(
            provider="symfony",
            state="ready",
            complete=True,
            mode="runtime",
            version=proc.stdout.strip() or None,
        )

    def check_file(
        self,
        workspace_root: Path,
        relative_path: str,
        *,
        trust_project_code: Any = False,
        source_only: bool = False,
        require_complete: bool = True,
    ) -> tuple[tuple[Diagnostic, ...], ProviderStatus, str]:
        """Run Symfony diagnostics for one saved file and return (diagnostics, status, content_sha256)."""
        normalized, target = normalize_relative_path(workspace_root, relative_path)
        raw_before = target.read_bytes()
        content_sha256 = hashlib.sha256(raw_before).hexdigest()
        text = raw_before.decode("utf-8")

        if not is_symfony_workspace(workspace_root):
            status = ProviderStatus(
                provider="symfony",
                state="not_applicable",
                complete=True,
                reason="No Symfony application detected in workspace.",
            )
            return (), status, content_sha256

        if not source_only:
            require_project_trust(trust_project_code)

        resolved = self._resolve_binary()
        if resolved is None:
            status = ProviderStatus(
                provider="symfony",
                state="unavailable",
                complete=False,
                mode="source-only" if source_only else "runtime",
                reason="Symfony Language Tools binary (symfony-lsp) is unavailable.",
            )
            if require_complete:
                raise IncompleteAnalysisError(status.reason or "Symfony provider is unavailable.", provider=status)
            return (), status, content_sha256

        root = workspace_root.resolve()
        command = [
            resolved,
            "check",
            "--format=json",
            f"--workspace={root}",
            *(["--source-only"] if source_only else []),
            str(target),
        ]
        try:
            proc = subprocess.run(
                command,
                cwd=root,
                capture_output=True,
                text=True,
                timeout=self._timeout,
            )
        except (OSError, subprocess.TimeoutExpired) as error:
            status = ProviderStatus(
                provider="symfony",
                state="unavailable",
                complete=False,
                mode="source-only" if source_only else "runtime",
                reason=f"Symfony diagnostics execution failed: {error}",
            )
            if require_complete:
                raise IncompleteAnalysisError(status.reason or "Symfony diagnostics execution failed.", provider=status) from None
            return (), status, content_sha256

        raw_after = target.read_bytes()
        if hashlib.sha256(raw_after).hexdigest() != content_sha256:
            status = ProviderStatus(
                provider="symfony",
                state="incomplete",
                complete=False,
                mode="source-only" if source_only else "runtime",
                reason=f"Saved file {normalized!r} changed during Symfony diagnostics.",
            )
            if require_complete:
                raise IncompleteAnalysisError(status.reason or "Document changed during Symfony diagnostics.", provider=status)
            return (), status, content_sha256

        payload = self._parse_payload(proc.stdout, proc.returncode, source_only=source_only, require_complete=require_complete)
        if isinstance(payload, ProviderStatus):
            return (), payload, content_sha256

        version = payload.get("tool", {}).get("version") if isinstance(payload.get("tool"), dict) else None
        errors_raw = payload.get("errors")
        errors = tuple(item for item in errors_raw if isinstance(item, dict)) if isinstance(errors_raw, list) else ()
        projects = payload.get("projects") if isinstance(payload.get("projects"), list) else []
        project_complete = bool(projects) and all(isinstance(p, dict) and p.get("complete") is True for p in projects)
        payload_complete = payload.get("complete") is True and project_complete
        modes = {
            p.get("analysis", {}).get("mode")
            for p in projects
            if isinstance(p, dict) and isinstance(p.get("analysis"), dict) and isinstance(p["analysis"].get("mode"), str)
        }
        effective_mode = "source-only" if source_only or modes == {"source-only"} else ("runtime" if "runtime" in modes else None)

        coordinates = payload.get("coordinates") if isinstance(payload.get("coordinates"), dict) else {}
        encoding = coordinates.get("characterEncoding", "utf-16")
        if encoding != "utf-16":
            status = ProviderStatus(
                provider="symfony",
                state="incomplete",
                complete=False,
                mode=effective_mode,
                version=version,
                reason=f"Unsupported Symfony diagnostic coordinate encoding: {encoding!r}",
                errors=errors,
            )
            if require_complete:
                raise IncompleteAnalysisError(status.reason or "Unsupported coordinate encoding.", provider=status)
            return (), status, content_sha256

        diagnostics: list[Diagnostic] = []
        raw_diagnostics = payload.get("diagnostics")
        if isinstance(raw_diagnostics, list):
            for item in raw_diagnostics:
                if not isinstance(item, dict):
                    continue
                item_path = item.get("workspacePath") or item.get("path")
                if not isinstance(item_path, str):
                    continue
                if _strip_leading_dot_slash(item_path) != normalized:
                    continue
                rng = item.get("range")
                if not isinstance(rng, dict) or not isinstance(rng.get("start"), dict) or not isinstance(rng.get("end"), dict):
                    raise ValueError(f"Malformed Symfony diagnostic range: {item!r}")
                converted_range = convert_range_utf16_to_codepoint(
                    text,
                    rng["start"]["line"],
                    rng["start"]["character"],
                    rng["end"]["line"],
                    rng["end"]["character"],
                )
                provenance = dict(item["provenance"]) if isinstance(item.get("provenance"), dict) else {}
                if "baseline" in item:
                    provenance["baseline"] = item["baseline"]
                diagnostics.append(
                    Diagnostic(
                        path=normalized,
                        range=converted_range,
                        severity=severity_from_name(item.get("severity")),
                        code=item.get("code"),
                        source=str(item.get("source") or "symfony"),
                        message=str(item.get("message") or ""),
                        provenance=provenance,
                    )
                )

        if proc.returncode == EXIT_INVOCATION:
            reason = errors[0].get("message") if errors else "Symfony diagnostics rejected the invocation."
            status = ProviderStatus(
                provider="symfony",
                state="incomplete",
                complete=False,
                mode=effective_mode,
                version=version,
                reason=str(reason),
                errors=errors,
            )
            if require_complete:
                raise IncompleteAnalysisError(f"Symfony diagnostics invocation failed (exit 11): {status.reason}", provider=status)
            return tuple(diagnostics), status, content_sha256

        if proc.returncode == EXIT_OPERATIONAL or not payload_complete or proc.returncode not in (EXIT_SUCCESS, EXIT_DIAGNOSTICS):
            reason = errors[0].get("message") if errors else f"Symfony diagnostics incomplete (exit {proc.returncode})."
            status = ProviderStatus(
                provider="symfony",
                state="incomplete",
                complete=False,
                mode=effective_mode,
                version=version,
                reason=str(reason),
                errors=errors,
            )
            if require_complete:
                raise IncompleteAnalysisError(f"Symfony diagnostics incomplete (exit {proc.returncode}): {status.reason}", provider=status)
            return tuple(diagnostics), status, content_sha256

        if source_only or effective_mode == "source-only":
            status = ProviderStatus(
                provider="symfony",
                state="source_only",
                complete=False,
                mode="source-only",
                version=version,
                reason="Source-only Symfony analysis has reduced coverage without runtime indexing.",
                errors=errors,
            )
            if require_complete:
                raise IncompleteAnalysisError(status.reason or "Source-only Symfony analysis is incomplete.", provider=status)
            return tuple(diagnostics), status, content_sha256

        status = ProviderStatus(
            provider="symfony",
            state="ready",
            complete=True,
            mode=effective_mode or "runtime",
            version=version,
            errors=errors,
        )
        return tuple(diagnostics), status, content_sha256

    def _parse_payload(
        self,
        stdout: str,
        returncode: int,
        *,
        source_only: bool,
        require_complete: bool,
    ) -> dict[str, Any] | ProviderStatus:
        try:
            payload = json.loads(stdout)
            if not isinstance(payload, dict) or payload.get("schemaVersion") != 1:
                raise ValueError("Expected Symfony check JSON schemaVersion 1")
            return payload
        except (ValueError, TypeError) as error:
            status = ProviderStatus(
                provider="symfony",
                state="incomplete",
                complete=False,
                mode="source-only" if source_only else "runtime",
                reason=f"Invalid Symfony diagnostics JSON output (exit {returncode}): {error}",
            )
            if require_complete:
                raise IncompleteAnalysisError(status.reason or "Invalid Symfony diagnostics output.", provider=status) from None
            return status
