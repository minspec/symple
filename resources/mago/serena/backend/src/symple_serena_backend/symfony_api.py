"""Structured Symfony REPL facade (`s.symfony`) backed by `symple-php-domain`."""
from __future__ import annotations

from pathlib import Path
from typing import TYPE_CHECKING, Any

from serena.repl.facade import FacadeApi, facade_method

from symple_php_domain.diagnostics import compose_file_diagnostics
from symple_php_domain.freshness import is_project_code_authorized
from symple_php_domain.models import OPERATION_CONTRACTS
from symple_php_domain.symfony import SymfonyDiagnosticsProvider

if TYPE_CHECKING:
    from serena.agent import SerenaAgent


class SymfonyApi(FacadeApi):
    """Expose completeness-preserving Symfony diagnostics and capability metadata."""

    def __init__(self, agent: "SerenaAgent") -> None:
        super().__init__(
            agent,
            "symfony",
            "Structured Symfony diagnostics and provider status with explicit completeness and provenance.",
        )

    @facade_method(uses_project_server=True)
    def get_file_diagnostics(self, relative_path: str, source_only: bool = False) -> dict[str, Any]:
        """
        Return combined Mago and Symfony diagnostics with explicit completeness and provenance.

        Unlike `s.lsp.get_diagnostics_for_file`, this returns the full provider
        status envelope even when analysis is incomplete (`complete: false`) or
        explicitly run in `source_only=True` mode so missing coverage stays visible.

        :param relative_path: project-relative path to a saved PHP or Twig file.
        :param source_only: if True, run Symfony in source-only mode (reduced coverage).
        :return: structured diagnostics report dictionary.
        """
        project = self._agent.get_active_project_or_raise()
        project.validate_relative_path(relative_path)
        project.ls_sync_file_system_changes()
        ls_manager = project.get_language_server_manager_or_raise()
        server = ls_manager.get_language_server(relative_path)
        collector = getattr(server, "collect_file_diagnostics_report", None)
        if collector is not None:
            report = collector(relative_path, source_only=source_only, require_complete=False)
            return report.to_dict()
        report = compose_file_diagnostics(
            Path(project.project_root),
            relative_path,
            mago_supplier=None,
            symfony_provider=SymfonyDiagnosticsProvider(),
            trust_project_code=is_project_code_authorized(),
            source_only=source_only,
            require_complete=False,
        )
        return report.to_dict()

    @facade_method(uses_project_server=True)
    def check_status(self) -> dict[str, Any]:
        """Return Symfony provider availability and declared operation contracts for the active project."""
        project = self._agent.get_active_project_or_raise()
        status = SymfonyDiagnosticsProvider().check_availability(Path(project.project_root))
        return {
            "provider": status.to_dict(),
            "contracts": [contract.to_dict() for contract in OPERATION_CONTRACTS],
        }
