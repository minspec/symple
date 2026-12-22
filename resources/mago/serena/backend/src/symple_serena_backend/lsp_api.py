"""Extended Serena REPL LSP facade with preparation-guarded graph queries."""
from __future__ import annotations

from pathlib import Path
from typing import TYPE_CHECKING, Any

from serena.repl.api.lsp_api import LspApi
from serena.repl.facade import facade_method
from serena.tools.symbol_tools import RestartLanguageServerTool

from symple_php_domain.freshness import PreparationGuard, is_project_code_authorized, preparation_generation

if TYPE_CHECKING:
    from serena.agent import SerenaAgent


class SympleLspApi(LspApi):
    """Unmodified-Serena LspApi subclass exposing Mago dependency graph queries."""

    def __init__(self, agent: "SerenaAgent", *, guard: PreparationGuard | None = None) -> None:
        super().__init__(agent)
        self._guard = guard if guard is not None else PreparationGuard(self._verify_generation)

    def _verify_generation(self) -> str | None:
        project = Path(self._get_project().project_root)
        return preparation_generation(project, trust_project_code=is_project_code_authorized())

    @facade_method(uses_project_server=True, optional=True, corresponding_tool=RestartLanguageServerTool)
    def restart_language_server(self) -> str:
        """
        Restarts the language server(s).

        Use this only on explicit user request or after confirmation; it may be necessary if a language server hangs.

        :return: a success message
        """
        self._guard.invalidate()
        return super().restart_language_server()

    @facade_method(uses_project_server=True)
    def get_symbol_references(self, relative_path: str, symbol: str, member: str = "") -> dict[str, Any]:
        """
        Gets the selected language server's current dependency graph references.

        These edges express analysis dependencies, including supported external
        analyzer contributions. They carry no source positions, do not represent
        measured runtime calls, and are separate from find_referencing_symbols.
        A backend without this capability reports an error.

        :param relative_path: a project-relative source file selecting the workspace/backend.
        :param symbol: the fully qualified owner symbol, using backend naming conventions.
        :param member: optional member name, such as __construct; empty selects the owner.
        :return: the server's source identifier and typed dependency edges, unchanged.
        """
        project = self._get_project()

        def query() -> dict[str, Any]:
            project.ls_sync_file_system_changes()
            server = self._create_symbol_retriever().get_language_server(relative_path)
            request = getattr(server, "request_symbol_references", None)
            if request is None:
                raise ValueError("Selected language server does not support dependency graph queries")
            return request(relative_path, symbol, member)

        return self._guard.run_guarded(
            self.restart_language_server,
            query,
            validate=lambda: project.validate_relative_path(relative_path),
        )
