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
from typing import Any, Sequence

from .freshness import require_project_trust
from .models import (
    Diagnostic,
    IncompleteAnalysisError,
    ProjectDiagnosticsReport,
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


def normalize_project_target(workspace_root: Path, target_spec: str) -> tuple[str, str]:
    """Validate a workspace-relative file, directory, or glob target for `symfony-lsp check`."""
    if not isinstance(target_spec, str) or not target_spec or target_spec.startswith("/") or "\\" in target_spec:
        raise ValueError(f"Expected a workspace-relative POSIX path or glob, got: {target_spec!r}")
    if "\x00" in target_spec:
        raise ValueError(f"Invalid NUL byte in path target: {target_spec!r}")
    cleaned = _strip_leading_dot_slash(target_spec)
    segments = [segment for segment in cleaned.split("/") if segment]
    if not segments or any(segment in (".", "..") for segment in segments):
        raise ValueError(f"Path target must stay inside workspace: {target_spec!r}")
    root = workspace_root.resolve()
    if any(ch in cleaned for ch in "*?["):
        return cleaned, cleaned
    target = (root / cleaned).resolve()
    if not target.is_relative_to(root) or not target.exists():
        raise ValueError(f"Target path does not exist inside workspace: {target_spec!r}")
    return target.relative_to(root).as_posix(), str(target)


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

        status = self._evaluate_status(
            payload,
            proc.returncode,
            source_only=source_only,
            effective_mode=effective_mode,
            version=version,
            errors=errors,
            payload_complete=payload_complete,
        )
        if require_complete and not status.complete:
            raise IncompleteAnalysisError(status.reason or "Symfony diagnostics are incomplete.", provider=status)
        return tuple(diagnostics), status, content_sha256

    def _snapshot_project_files(self, root: Path, normalized_targets: Sequence[str]) -> dict[str, str]:
        """Hash candidate saved files before running `symfony-lsp check` so mid-scan edits are detected."""
        excluded_dirs = {".git", "var", "vendor", "node_modules", ".serena", ".symple", ".phpunit.cache"}
        suffixes = (".php", ".twig", ".yaml", ".yml", ".xml")
        snapshots: dict[str, str] = {}

        def record_file(path: Path) -> None:
            if len(snapshots) >= 20_000 or path.is_symlink() or not path.is_file():
                return
            resolved = path.resolve()
            if not resolved.is_relative_to(root):
                return
            rel = resolved.relative_to(root).as_posix()
            if rel in snapshots:
                return
            try:
                snapshots[rel] = hashlib.sha256(resolved.read_bytes()).hexdigest()
            except OSError:
                pass

        def walk_dir(base: Path) -> None:
            for dirpath, dirnames, filenames in os.walk(base):
                dirnames[:] = sorted(d for d in dirnames if d not in excluded_dirs)
                for filename in sorted(filenames):
                    if filename.lower().endswith(suffixes):
                        record_file(Path(dirpath) / filename)

        if not normalized_targets:
            walk_dir(root)
            return snapshots

        for target_spec in normalized_targets:
            if any(ch in target_spec for ch in "{}"):
                walk_dir(root)
                return snapshots
            if any(ch in target_spec for ch in "*?["):
                for matched in sorted(root.glob(target_spec)):
                    if matched.is_dir():
                        walk_dir(matched)
                    else:
                        record_file(matched)
            else:
                candidate = (root / target_spec).resolve()
                if candidate.is_dir():
                    walk_dir(candidate)
                else:
                    record_file(candidate)
        return snapshots

    def check_project(
        self,
        workspace_root: Path,
        paths: Sequence[str] = (),
        *,
        trust_project_code: Any = False,
        source_only: bool = False,
        require_complete: bool = True,
    ) -> ProjectDiagnosticsReport:
        """Run full-stack Symfony diagnostics across the workspace or selected paths/globs."""
        root = workspace_root.resolve()
        normalized_paths: list[str] = []
        cli_targets: list[str] = []
        for spec in paths:
            norm, cli_arg = normalize_project_target(root, spec)
            normalized_paths.append(norm)
            cli_targets.append(cli_arg)

        if not is_symfony_workspace(root):
            status = ProviderStatus(
                provider="symfony",
                state="not_applicable",
                complete=True,
                reason="No Symfony application detected in workspace.",
            )
            return ProjectDiagnosticsReport(
                paths=tuple(normalized_paths),
                complete=True,
                providers=(status,),
                diagnostics=(),
            )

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
            report = ProjectDiagnosticsReport(
                paths=tuple(normalized_paths),
                complete=False,
                providers=(status,),
                diagnostics=(),
            )
            if require_complete:
                raise IncompleteAnalysisError(status.reason or "Symfony provider is unavailable.", report=report, provider=status)
            return report

        before_hashes = self._snapshot_project_files(root, normalized_paths)
        command = [
            resolved,
            "check",
            "--format=json",
            f"--workspace={root}",
            *(["--source-only"] if source_only else []),
            *cli_targets,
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
            report = ProjectDiagnosticsReport(
                paths=tuple(normalized_paths),
                complete=False,
                providers=(status,),
                diagnostics=(),
            )
            if require_complete:
                raise IncompleteAnalysisError(status.reason or "Symfony diagnostics execution failed.", report=report, provider=status) from None
            return report

        after_hashes = self._snapshot_project_files(root, normalized_paths)
        if after_hashes != before_hashes:
            status = ProviderStatus(
                provider="symfony",
                state="incomplete",
                complete=False,
                mode="source-only" if source_only else "runtime",
                reason="Workspace files changed during Symfony project diagnostics.",
            )
            report = ProjectDiagnosticsReport(
                paths=tuple(normalized_paths),
                complete=False,
                providers=(status,),
                diagnostics=(),
            )
            if require_complete:
                raise IncompleteAnalysisError(status.reason or "Workspace files changed during Symfony diagnostics.", report=report, provider=status)
            return report

        payload = self._parse_payload(proc.stdout, proc.returncode, source_only=source_only, require_complete=False)
        if isinstance(payload, ProviderStatus):
            report = ProjectDiagnosticsReport(
                paths=tuple(normalized_paths),
                complete=False,
                providers=(payload,),
                diagnostics=(),
            )
            if require_complete:
                raise IncompleteAnalysisError(payload.reason or "Invalid Symfony diagnostics output.", report=report, provider=payload)
            return report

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
            report = ProjectDiagnosticsReport(
                paths=tuple(normalized_paths),
                complete=False,
                providers=(status,),
                diagnostics=(),
            )
            if require_complete:
                raise IncompleteAnalysisError(status.reason or "Unsupported coordinate encoding.", report=report, provider=status)
            return report

        texts: dict[str, str] = {}
        file_changed = False
        diagnostics: list[Diagnostic] = []
        raw_diagnostics = payload.get("diagnostics")
        if isinstance(raw_diagnostics, list):
            for item in raw_diagnostics:
                if not isinstance(item, dict):
                    continue
                item_path = item.get("workspacePath") or item.get("path")
                if not isinstance(item_path, str):
                    continue
                rel = _strip_leading_dot_slash(item_path)
                target = (root / rel).resolve()
                if not target.is_relative_to(root) or not target.is_file():
                    continue
                norm_rel = target.relative_to(root).as_posix()
                if norm_rel not in texts:
                    try:
                        raw_bytes = target.read_bytes()
                    except OSError:
                        file_changed = True
                        break
                    current_sha = hashlib.sha256(raw_bytes).hexdigest()
                    if norm_rel not in before_hashes or before_hashes[norm_rel] != current_sha:
                        file_changed = True
                        break
                    texts[norm_rel] = raw_bytes.decode("utf-8")
                rng = item.get("range")
                if not isinstance(rng, dict) or not isinstance(rng.get("start"), dict) or not isinstance(rng.get("end"), dict):
                    raise ValueError(f"Malformed Symfony diagnostic range: {item!r}")
                converted_range = convert_range_utf16_to_codepoint(
                    texts[norm_rel],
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
                        path=norm_rel,
                        range=converted_range,
                        severity=severity_from_name(item.get("severity")),
                        code=item.get("code"),
                        source=str(item.get("source") or "symfony"),
                        message=str(item.get("message") or ""),
                        provenance=provenance,
                    )
                )

        if file_changed or self._snapshot_project_files(root, normalized_paths) != before_hashes:
            status = ProviderStatus(
                provider="symfony",
                state="incomplete",
                complete=False,
                mode=effective_mode,
                version=version,
                reason="Workspace files changed while translating Symfony project diagnostics.",
                errors=errors,
            )
            report = ProjectDiagnosticsReport(
                paths=tuple(normalized_paths),
                complete=False,
                providers=(status,),
                diagnostics=(),
            )
            if require_complete:
                raise IncompleteAnalysisError(status.reason or "Workspace files changed.", report=report, provider=status)
            return report

        diagnostics.sort(key=lambda d: (d.path, d.range.start.line, d.range.start.character, d.source, str(d.code or ""), d.message))
        status = self._evaluate_status(
            payload,
            proc.returncode,
            source_only=source_only,
            effective_mode=effective_mode,
            version=version,
            errors=errors,
            payload_complete=payload_complete,
        )
        report = ProjectDiagnosticsReport(
            paths=tuple(normalized_paths),
            complete=status.complete,
            providers=(status,),
            diagnostics=tuple(diagnostics),
        )
        if require_complete and not status.complete:
            raise IncompleteAnalysisError(status.reason or "Symfony diagnostics are incomplete.", report=report, provider=status)
        return report

    def _evaluate_status(
        self,
        payload: dict[str, Any],
        returncode: int,
        *,
        source_only: bool,
        effective_mode: str | None,
        version: str | None,
        errors: tuple[dict[str, Any], ...],
        payload_complete: bool,
    ) -> ProviderStatus:
        if returncode == EXIT_INVOCATION:
            reason = errors[0].get("message") if errors else "Symfony diagnostics rejected the invocation."
            return ProviderStatus(
                provider="symfony",
                state="incomplete",
                complete=False,
                mode=effective_mode,
                version=version,
                reason=f"Symfony diagnostics invocation failed (exit 11): {reason}",
                errors=errors,
            )

        if returncode == EXIT_OPERATIONAL or not payload_complete or returncode not in (EXIT_SUCCESS, EXIT_DIAGNOSTICS):
            reason = errors[0].get("message") if errors else f"Symfony diagnostics incomplete (exit {returncode})."
            return ProviderStatus(
                provider="symfony",
                state="incomplete",
                complete=False,
                mode=effective_mode,
                version=version,
                reason=f"Symfony diagnostics incomplete (exit {returncode}): {reason}",
                errors=errors,
            )

        if source_only or effective_mode == "source-only":
            return ProviderStatus(
                provider="symfony",
                state="source_only",
                complete=False,
                mode="source-only",
                version=version,
                reason="Source-only Symfony analysis has reduced coverage without runtime indexing.",
                errors=errors,
            )

        return ProviderStatus(
            provider="symfony",
            state="ready",
            complete=True,
            mode=effective_mode or "runtime",
            version=version,
            errors=errors,
        )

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
