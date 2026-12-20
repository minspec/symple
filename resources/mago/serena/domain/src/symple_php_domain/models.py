"""Host-agnostic typed models, contracts, and failure semantics for PHP/Symfony operations."""
from __future__ import annotations

from dataclasses import dataclass, field
from typing import Any, Literal

ProviderState = Literal["ready", "not_applicable", "source_only", "incomplete", "unknown", "unavailable"]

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
class DiagnosticsObservation:
    """Versioned diagnostics publication distinguishing confirmed empty from unconfirmed/stale."""

    diagnostics: tuple[Diagnostic, ...] = ()
    completeness: Literal["complete", "partial", "unknown", "unavailable"] = "complete"
    document_version: int | None = None
    published_version: int | None = None
    reason: str | None = None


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


@dataclass(frozen=True)
class ProjectDiagnosticsReport:
    paths: tuple[str, ...]
    complete: bool
    providers: tuple[ProviderStatus, ...]
    diagnostics: tuple[Diagnostic, ...]

    def to_dict(self) -> dict[str, Any]:
        return {
            "paths": list(self.paths),
            "complete": self.complete,
            "providers": [provider.to_dict() for provider in self.providers],
            "diagnostics": [diagnostic.to_dict() for diagnostic in self.diagnostics],
        }


@dataclass(frozen=True)
class ServiceDependency:
    position: int
    service_id: str
    resolved_service_id: str | None
    resolved_class: str | None

    def to_dict(self) -> dict[str, Any]:
        return {
            "position": self.position,
            "service_id": self.service_id,
            "resolved_service_id": self.resolved_service_id,
            "resolved_class": self.resolved_class,
        }


@dataclass(frozen=True)
class ServiceConsumer:
    service_id: str
    consumer_class: str | None
    position: int
    injected_id: str

    def to_dict(self) -> dict[str, Any]:
        return {
            "service_id": self.service_id,
            "class": self.consumer_class,
            "position": self.position,
            "injected_id": self.injected_id,
        }


@dataclass(frozen=True)
class ServiceBindingReport:
    query: str
    found: bool
    complete: bool
    preparation_generation: str | None
    service_id: str | None = None
    resolved_class: str | None = None
    alias_chain: tuple[str, ...] = ()
    dependencies: tuple[ServiceDependency, ...] = ()
    tags: dict[str, Any] = field(default_factory=dict)
    consumers: tuple[ServiceConsumer, ...] = ()
    matches: tuple[str, ...] = ()
    reason: str | None = None

    def to_dict(self) -> dict[str, Any]:
        return {
            "query": self.query,
            "found": self.found,
            "complete": self.complete,
            "preparation_generation": self.preparation_generation,
            "service_id": self.service_id,
            "resolved_class": self.resolved_class,
            "alias_chain": list(self.alias_chain),
            "dependencies": [dep.to_dict() for dep in self.dependencies],
            "tags": dict(self.tags),
            "consumers": [consumer.to_dict() for consumer in self.consumers],
            "matches": list(self.matches),
            "reason": self.reason,
        }


class IncompleteAnalysisError(RuntimeError):
    """Raised whenever analysis cannot be certified complete and must not look clean."""

    def __init__(
        self,
        message: str,
        *,
        report: FileDiagnosticsReport | ProjectDiagnosticsReport | None = None,
        provider: ProviderStatus | None = None,
    ) -> None:
        super().__init__(message)
        self.report = report
        self.provider = provider


@dataclass(frozen=True)
class OperationContract:
    name: str
    primitive: Literal["diagnose", "graph", "resolve", "references", "edit"]
    description: str
    suppliers: tuple[str, ...]
    write_owner: str | None
    requires_project_trust: bool
    requires_preparation_freshness: bool
    preserves_incomplete_status: bool

    def to_dict(self) -> dict[str, Any]:
        return {
            "name": self.name,
            "primitive": self.primitive,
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
        primitive="diagnose",
        description="Combine saved-file PHP diagnostics from Mago with Symfony framework diagnostics across PHP, Twig, YAML, and XML for matching document revision and complete runtime state.",
        suppliers=("mago", "symfony"),
        write_owner=None,
        requires_project_trust=True,
        requires_preparation_freshness=False,
        preserves_incomplete_status=True,
    ),
    OperationContract(
        name="project_diagnostics",
        primitive="diagnose",
        description="Run full-stack Symfony diagnostics across the workspace or selected paths/globs with explicit completeness and UTF-16 -> code-point translation.",
        suppliers=("symfony",),
        write_owner=None,
        requires_project_trust=True,
        requires_preparation_freshness=False,
        preserves_incomplete_status=True,
    ),
    OperationContract(
        name="symfony_graph",
        primitive="graph",
        description="Traverse Symple's freshness-verified compiled Symfony semantic graph (services, PHP symbols, routes, templates, events, commands, messages) by node ID for definitions, neighbors, blast-radius impact, and node search without regex scanning or cursor offsets.",
        suppliers=("symfony-graph", "php-ast", "twig-ast"),
        write_owner=None,
        requires_project_trust=True,
        requires_preparation_freshness=True,
        preserves_incomplete_status=True,
    ),
    OperationContract(
        name="resolve_service",
        primitive="resolve",
        description="Resolve a Symfony service ID, interface alias, or class FQCN against the freshness-verified compiled dev container reference, including alias chain, constructor dependencies, tags, and reverse consumers.",
        suppliers=("symfony-container",),
        write_owner=None,
        requires_project_trust=True,
        requires_preparation_freshness=True,
        preserves_incomplete_status=True,
    ),
    OperationContract(
        name="symbol_references",
        primitive="references",
        description="Forward Mago's typed dependency graph edges with compiled Symfony container wiring freshness enforcement.",
        suppliers=("mago",),
        write_owner=None,
        requires_project_trust=True,
        requires_preparation_freshness=True,
        preserves_incomplete_status=True,
    ),
    OperationContract(
        name="php_structure_and_edits",
        primitive="edit",
        description="Provide PHP AST/symbol navigation, definitions, and PHP source edits through Mago.",
        suppliers=("mago",),
        write_owner="mago",
        requires_project_trust=True,
        requires_preparation_freshness=False,
        preserves_incomplete_status=False,
    ),
)
