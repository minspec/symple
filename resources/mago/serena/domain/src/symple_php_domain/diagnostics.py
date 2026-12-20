"""Host-agnostic composition of Mago and Symfony file diagnostics."""
from __future__ import annotations

import hashlib
from pathlib import Path
from typing import Any, Callable, Sequence

from .models import (
    Diagnostic,
    DiagnosticsObservation,
    FileDiagnosticsReport,
    IncompleteAnalysisError,
    ProviderStatus,
)
from .symfony import SymfonyDiagnosticsProvider, normalize_relative_path


def is_php_path(relative_path: str) -> bool:
    return relative_path.lower().endswith(".php")


def is_twig_path(relative_path: str) -> bool:
    return relative_path.lower().endswith(".twig")


def is_symfony_config_path(relative_path: str) -> bool:
    return relative_path.lower().endswith((".yaml", ".yml", ".xml"))


def is_symfony_supported_path(relative_path: str) -> bool:
    return is_php_path(relative_path) or is_twig_path(relative_path) or is_symfony_config_path(relative_path)


def compose_file_diagnostics(
    workspace_root: Path,
    relative_path: str,
    *,
    mago_supplier: Callable[[str], Sequence[Diagnostic] | DiagnosticsObservation | None] | None = None,
    symfony_provider: SymfonyDiagnosticsProvider | None = None,
    trust_project_code: Any = False,
    source_only: bool = False,
    preparation_generation: str | None = None,
    require_complete: bool = True,
) -> FileDiagnosticsReport:
    """Combine compatible Mago and Symfony findings for one saved file revision.

    Both providers are verified against the exact saved file SHA-256 before and
    after collection so findings from different document revisions are never
    mixed. Incomplete or unavailable provider state is always preserved and
    raises IncompleteAnalysisError when `require_complete` is True.
    """
    normalized, target = normalize_relative_path(workspace_root, relative_path)
    before_sha256 = hashlib.sha256(target.read_bytes()).hexdigest()

    providers: list[ProviderStatus] = []
    combined: list[Diagnostic] = []

    if is_php_path(normalized):
        if mago_supplier is None:
            providers.append(
                ProviderStatus(
                    provider="mago",
                    state="unavailable",
                    complete=False,
                    reason="Mago diagnostics supplier was not provided for a PHP file.",
                )
            )
        else:
            raw_mago = mago_supplier(normalized)
            if raw_mago is None:
                providers.append(
                    ProviderStatus(
                        provider="mago",
                        state="unknown",
                        complete=False,
                        mode="lsp",
                        reason="Mago diagnostics supplier returned no publication for the current document.",
                    )
                )
            elif isinstance(raw_mago, DiagnosticsObservation):
                combined.extend(raw_mago.diagnostics)
                version_missing = (
                    raw_mago.document_version is not None and raw_mago.published_version is None
                )
                version_stale = (
                    raw_mago.document_version is not None
                    and raw_mago.published_version is not None
                    and raw_mago.published_version != raw_mago.document_version
                )
                if raw_mago.completeness == "unavailable":
                    providers.append(
                        ProviderStatus(
                            provider="mago",
                            state="unavailable",
                            complete=False,
                            mode="lsp",
                            reason=raw_mago.reason or "Mago diagnostics provider is unavailable.",
                        )
                    )
                elif raw_mago.completeness == "unknown" or version_missing or version_stale:
                    reason = raw_mago.reason
                    if not reason:
                        if version_stale:
                            reason = (
                                f"Mago diagnostics publication is stale "
                                f"(published v{raw_mago.published_version}, document v{raw_mago.document_version})."
                            )
                        elif version_missing:
                            reason = (
                                f"No Mago diagnostics publication observed for document v{raw_mago.document_version}."
                            )
                        else:
                            reason = "Mago diagnostics completeness is unknown."
                    providers.append(
                        ProviderStatus(
                            provider="mago",
                            state="unknown",
                            complete=False,
                            mode="lsp",
                            reason=reason,
                        )
                    )
                elif raw_mago.completeness == "partial":
                    providers.append(
                        ProviderStatus(
                            provider="mago",
                            state="incomplete",
                            complete=False,
                            mode="lsp",
                            reason=raw_mago.reason or "Mago diagnostics observation is partial.",
                        )
                    )
                else:
                    providers.append(ProviderStatus(provider="mago", state="ready", complete=True, mode="lsp"))
            else:
                mago_findings = tuple(raw_mago)
                combined.extend(mago_findings)
                providers.append(ProviderStatus(provider="mago", state="ready", complete=True, mode="lsp"))
    else:
        providers.append(
            ProviderStatus(
                provider="mago",
                state="not_applicable",
                complete=True,
                reason="Mago LSP diagnostics apply to PHP source files.",
            )
        )

    sf_provider = symfony_provider if symfony_provider is not None else SymfonyDiagnosticsProvider()
    sf_findings, sf_status, sf_sha256 = sf_provider.check_file(
        workspace_root,
        normalized,
        trust_project_code=trust_project_code,
        source_only=source_only,
        require_complete=False,
    )
    providers.append(sf_status)
    combined.extend(sf_findings)

    after_sha256 = hashlib.sha256(target.read_bytes()).hexdigest()
    if after_sha256 != before_sha256 or sf_sha256 != before_sha256:
        revision_status = ProviderStatus(
            provider="composition",
            state="incomplete",
            complete=False,
            reason=f"Saved file {normalized!r} changed while combining provider diagnostics.",
        )
        providers.append(revision_status)
        report = FileDiagnosticsReport(
            relative_path=normalized,
            content_sha256=before_sha256,
            complete=False,
            providers=tuple(providers),
            diagnostics=tuple(combined),
            preparation_generation=preparation_generation,
        )
        if require_complete:
            raise IncompleteAnalysisError(revision_status.reason or "Document revision changed.", report=report, provider=revision_status)
        return report

    combined.sort(key=lambda d: (d.range.start.line, d.range.start.character, d.source, str(d.code or ""), d.message))
    complete = all(status.complete for status in providers)
    report = FileDiagnosticsReport(
        relative_path=normalized,
        content_sha256=before_sha256,
        complete=complete,
        providers=tuple(providers),
        diagnostics=tuple(combined),
        preparation_generation=preparation_generation,
    )
    if require_complete and not complete:
        reasons = [f"{p.provider}: {p.reason or p.state}" for p in providers if not p.complete]
        raise IncompleteAnalysisError(
            "Incomplete diagnostics for " + normalized + " (" + "; ".join(reasons) + ")",
            report=report,
            provider=next((p for p in providers if not p.complete), None),
        )
    return report
