"""Host-agnostic typed models, contracts, and failure semantics for PHP/Symfony operations."""
from __future__ import annotations

from dataclasses import dataclass, field
from typing import Any, Literal

ProviderState = Literal["ready", "not_applicable", "source_only", "incomplete", "unavailable"]

SEVERITY_BY_NAME: dict[str, int] = {
    "error": 1,
    "warning": 2,
    "information": 3,
    "info": 3,
    "hint": 4,
}


def severity_from_name(name: Any) -> int:
    if isinstance(name, int) and 1 <= name <= 4:
        return name
    if isinstance(name, str):
        mapped = SEVERITY_BY_NAME.get(name.strip().lower())
        if mapped is not None:
            return mapped
    raise ValueError(f"Unsupported diagnostic severity: {name!r}")


@dataclass(frozen=True)
class Position:
    line: int
    character: int

    def to_dict(self) -> dict[str, int]:
        return {"line": self.line, "character": self.character}


@dataclass(frozen=True)
class Range:
    start: Position
    end: Position

    def to_dict(self) -> dict[str, dict[str, int]]:
        return {"start": self.start.to_dict(), "end": self.end.to_dict()}


@dataclass(frozen=True)
class Diagnostic:
    path: str
    range: Range
    severity: int
    code: str | int | None
    source: str
    message: str
    provenance: dict[str, Any] = field(default_factory=dict)

    def to_dict(self) -> dict[str, Any]:
        data: dict[str, Any] = {
            "path": self.path,
            "range": self.range.to_dict(),
            "severity": self.severity,
            "code": self.code,
            "source": self.source,
            "message": self.message,
        }
        if self.provenance:
            data["provenance"] = dict(self.provenance)
        return data


@dataclass(frozen=True)
class ProviderStatus:
    provider: str
    state: ProviderState
    complete: bool
    mode: str | None = None
    reason: str | None = None
    version: str | None = None
    errors: tuple[dict[str, Any], ...] = ()

    def to_dict(self) -> dict[str, Any]:
        return {
            "provider": self.provider,
            "state": self.state,
            "complete": self.complete,
            "mode": self.mode,
            "reason": self.reason,
            "version": self.version,
            "errors": [dict(error) for error in self.errors],
        }


@dataclass(frozen=True)
class FileDiagnosticsReport:
    relative_path: str
    content_sha256: str
    complete: bool
    providers: tuple[ProviderStatus, ...]
    diagnostics: tuple[Diagnostic, ...]
    preparation_generation: str | None = None

    def to_dict(self) -> dict[str, Any]:
        return {
            "relative_path": self.relative_path,
            "content_sha256": self.content_sha256,
            "complete": self.complete,
            "preparation_generation": self.preparation_generation,
            "providers": [provider.to_dict() for provider in self.providers],
            "diagnostics": [diagnostic.to_dict() for diagnostic in self.diagnostics],
        }


class IncompleteAnalysisError(RuntimeError):
    """Raised whenever analysis cannot be certified complete and must not look clean."""

    def __init__(self, message: str, *, report: FileDiagnosticsReport | None = None, provider: ProviderStatus | None = None) -> None:
        super().__init__(message)
        self.report = report
        self.provider = provider


@dataclass(frozen=True)
class OperationContract:
    name: str
    description: str
    suppliers: tuple[str, ...]
    write_owner: str | None
    requires_project_trust: bool
    requires_preparation_freshness: bool
    preserves_incomplete_status: bool

    def to_dict(self) -> dict[str, Any]:
        return {
            "name": self.name,
            "description": self.description,
            "suppliers": list(self.suppliers),
            "write_owner": self.write_owner,
            "requires_project_trust": self.requires_project_trust,
            "requires_preparation_freshness": self.requires_preparation_freshness,
            "preserves_incomplete_status": self.preserves_incomplete_status,
        }


OPERATION_CONTRACTS: tuple[OperationContract, ...] = (
    OperationContract(
        name="file_diagnostics",
        description="Combine saved-file PHP diagnostics from Mago and Symfony diagnostics from Symfony Language Tools for matching document revision and complete runtime state.",
        suppliers=("mago", "symfony"),
        write_owner=None,
        requires_project_trust=True,
        requires_preparation_freshness=False,
        preserves_incomplete_status=True,
    ),
    OperationContract(
        name="symbol_references",
        description="Forward Mago's typed dependency graph edges with compiled Symfony container wiring freshness enforcement.",
        suppliers=("mago",),
        write_owner=None,
        requires_project_trust=True,
        requires_preparation_freshness=True,
        preserves_incomplete_status=True,
    ),
    OperationContract(
        name="php_structure_and_edits",
        description="Provide PHP document symbols, definitions, location references, and PHP source edits through Mago.",
        suppliers=("mago",),
        write_owner="mago",
        requires_project_trust=True,
        requires_preparation_freshness=False,
        preserves_incomplete_status=False,
    ),
)
