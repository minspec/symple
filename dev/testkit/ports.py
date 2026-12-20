"""Pure test ports and observation models for Symple hexagonal tests.

This module MUST NOT import production resolvers or concrete transport adapters.
"""
from __future__ import annotations

from dataclasses import dataclass, field
from typing import Any, Protocol


@dataclass(frozen=True)
class BindingObservation:
    """Faithful capture of a binding-lookup attempt across any adapter."""

    raised: bool
    resolved_class: str | None = None
    found: bool | None = None
    complete: bool | None = None
    preparation_generation: str | None = None
    exception_type: str | None = None
    error: str | None = None
    raw: Any = None
    adapter: str = "unknown"


@dataclass(frozen=True)
class ResolutionObservation:
    """Normalized observation of a bare or typed graph/trace lookup."""

    surface: str
    found: bool
    primary_id: str | None
    ambiguous: bool | None
    candidates: tuple[str, ...] = ()
    related: tuple[str, ...] = ()
    status: str | None = None
    raw: Any = None


@dataclass(frozen=True)
class ContractVerdict:
    """Structured outcome of an independent behavioral contract check."""

    passed: bool
    violation_code: str | None = None
    detail: str = ""
    evidence: dict[str, Any] = field(default_factory=dict)

    def assert_passed(self) -> None:
        if not self.passed:
            code = self.violation_code or "CONTRACT_VIOLATION"
            raise AssertionError(f"[{code}] {self.detail} (evidence={self.evidence!r})")


class BindingLookupPort(Protocol):
    """Port for resolving a Symfony service/interface binding through any surface."""

    @property
    def name(self) -> str: ...

    def resolve_binding(self, interface_id: str) -> BindingObservation: ...


class WorkspaceControlPort(Protocol):
    """Port for driving workspace preparation and service-binding mutations."""

    def prepare(self) -> str:
        """Prepare the workspace and return the current preparation generation."""
        ...

    def set_binding(self, interface_id: str, concrete_class: str) -> None:
        """Mutate the workspace binding on disk without refreshing preparation."""
        ...

    def configured_binding(self, interface_id: str) -> str:
        """Independently read the current binding from workspace configuration."""
        ...
