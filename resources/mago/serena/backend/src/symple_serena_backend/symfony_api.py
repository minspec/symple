"""Graph-first Symfony REPL facade (`s.symfony`) backed by `symple-php-domain`."""
from __future__ import annotations

from pathlib import Path
from typing import TYPE_CHECKING, Any

from serena.repl.facade import FacadeApi, facade_method

from symple_php_domain.container import resolve_service_binding
from symple_php_domain.diagnostics import compose_file_diagnostics
from symple_php_domain.freshness import is_project_code_authorized
from symple_php_domain.graph import (
    graph_summary,
    resolve_graph_node,
    search_graph_nodes,
    traverse_graph,
)
from symple_php_domain.models import OPERATION_CONTRACTS
from symple_php_domain.symfony import SymfonyDiagnosticsProvider

if TYPE_CHECKING:
    from serena.agent import SerenaAgent


class SymfonyApi(FacadeApi):
    """Expose graph-first Symfony navigation, compiled DI bindings, and full-stack diagnostics.

    Prefer semantic graph traversal (`node`, `neighbors`, `impact`, `search_nodes`,
    `resolve_service`) and Mago's typed PHP dependency graph (`s.lsp.get_symbol_references`)
    over text/regex search or line/column offset inspection.
    """

    def __init__(self, agent: "SerenaAgent") -> None:
        super().__init__(
            agent,
            "symfony",
            "Graph-first Symfony navigation (services, PHP symbols, routes, templates, events, commands, messages) and completeness-preserving diagnostics.",
        )

    @facade_method(uses_project_server=True)
    def graph_summary(self) -> dict[str, Any]:
        """Return node and edge counts across Symple's freshness-verified Symfony semantic graph."""
        project = self._agent.get_active_project_or_raise()
        return graph_summary(
            Path(project.project_root),
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method(uses_project_server=True)
    def search_nodes(self, query: str = "", kind: str = "", limit: int = 50) -> dict[str, Any]:
        """
        Search compiled Symfony graph nodes by kind and substring without scanning files.

        :param query: optional substring filter against node ID, name, class, route path, or file.
        :param kind: optional node kind: service, symbol, route, template, event, command, message, attribute, entity, permission, form, component, config, parameter, translation, stimulus, workflow, firewall, env_var, or test.
        :param limit: maximum nodes returned (1-200).
        :return: structured node search result with preparation_generation.
        """
        project = self._agent.get_active_project_or_raise()
        return search_graph_nodes(
            Path(project.project_root),
            query=query,
            kind=kind or None,
            limit=limit,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method(uses_project_server=True)
    def node(self, query: str, kind: str = "", include_docs: bool = True) -> dict[str, Any]:
        """
        Resolve a semantic node by ID or name and return its metadata, direct edges, and live doc references.

        Examples: `route:app_home`, `service:App\\Contract`, `entity:App\\Entity\\Order`,
        `template:base.html.twig`, `config:config/packages/framework.yaml#framework`.

        :param query: semantic node ID (`<kind>:<name>`) or bare name/class.
        :param kind: optional kind disambiguator.
        :param include_docs: attach live Markdown doc sections mentioning this node (default True).
        :return: structured node report with incoming/outgoing typed edges and doc references.
        """
        project = self._agent.get_active_project_or_raise()
        return resolve_graph_node(
            Path(project.project_root),
            query,
            kind=kind or None,
            include_docs=include_docs,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method(uses_project_server=True)
    def neighbors(
        self,
        query: str,
        kind: str = "",
        direction: str = "both",
        edge_kinds: list[str] | tuple[str, ...] = (),
        depth: int = 1,
        limit: int = 50,
        include_docs: bool = True,
    ) -> dict[str, Any]:
        """
        Traverse a bounded multi-hop subgraph around a semantic node.

        Follow typed edges across layers (e.g. route -> controller -> rendered template -> parent template
        -> linked routes, or entity -> relations -> forms -> controllers) without cursor offsets or text search.

        :param query: root semantic node ID or name.
        :param kind: optional root node kind filter.
        :param direction: traversal direction (`in`, `out`, or `both`).
        :param edge_kinds: optional edge kind filter (e.g. `["injects", "aliases", "handled_by", "renders"]`).
        :param depth: traversal hop depth (1-6).
        :param limit: maximum nodes returned (1-200).
        :param include_docs: attach live Markdown doc sections mentioning visited nodes (default True).
        :return: connected subgraph dictionary (`root`, `nodes`, `edges`, `doc_references`).
        """
        project = self._agent.get_active_project_or_raise()
        return traverse_graph(
            Path(project.project_root),
            query,
            action="neighbors",
            kind=kind or None,
            direction=direction,
            edge_kinds=edge_kinds,
            depth=depth,
            limit=limit,
            include_docs=include_docs,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method(uses_project_server=True)
    def impact(
        self,
        query: str,
        kind: str = "",
        edge_kinds: list[str] | tuple[str, ...] = (),
        depth: int = 3,
        limit: int = 50,
        include_docs: bool = True,
    ) -> dict[str, Any]:
        """
        Compute incoming blast-radius impact across PHP, DI, routes, templates, entities, config, and live docs.

        Walks incoming dependency edges (injectors, aliases, callers, template inheritors, route references,
        event listeners, message handlers, entity relations, forms, permissions) and attaches Markdown doc
        sections referencing any impacted node in one traversal.

        :param query: target semantic node ID or name.
        :param kind: optional target node kind filter.
        :param edge_kinds: optional edge kind filter.
        :param depth: traversal hop depth (1-6, default 3).
        :param limit: maximum nodes returned (1-200).
        :param include_docs: attach live Markdown doc sections referencing impacted nodes (default True).
        :return: incoming impact subgraph dictionary (`root`, `nodes`, `edges`, `doc_references`).
        """
        project = self._agent.get_active_project_or_raise()
        return traverse_graph(
            Path(project.project_root),
            query,
            action="impact",
            kind=kind or None,
            direction="in",
            edge_kinds=edge_kinds,
            depth=depth,
            limit=limit,
            include_docs=include_docs,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method(uses_project_server=True)
    def resolve_service(self, query: str) -> dict[str, Any]:
        """
        Resolve a Symfony service ID, interface alias, or class FQCN from fresh compiled container facts.

        Fails closed with `IncompleteAnalysisError` when Symfony preparation is
        missing or stale instead of serving outdated container bindings.

        :param query: Symfony service ID, interface FQCN, or concrete class FQCN.
        :return: structured service binding report with alias chain, dependencies, tags, and consumers.
        """
        project = self._agent.get_active_project_or_raise()
        report = resolve_service_binding(
            Path(project.project_root),
            query,
            trust_project_code=is_project_code_authorized(),
        )
        return report.to_dict()

    @facade_method(uses_project_server=True)
    def get_file_diagnostics(self, relative_path: str, source_only: bool = False) -> dict[str, Any]:
        """
        Return combined Mago and Symfony diagnostics with explicit completeness and provenance.

        Unlike `s.lsp.get_diagnostics_for_file`, this returns the full provider
        status envelope even when analysis is incomplete (`complete: false`) or
        explicitly run in `source_only=True` mode so missing coverage stays visible.

        :param relative_path: project-relative path to a saved PHP, Twig, YAML, or XML file.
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
    def diagnose_project(
        self,
        paths: list[str] | tuple[str, ...] | str = (),
        source_only: bool = False,
    ) -> dict[str, Any]:
        """
        Run full-stack Symfony diagnostics across the project or selected relative paths/globs.

        Preserves explicit `complete` status and translates all UTF-16 ranges to
        Python code-point offsets against each saved file.

        :param paths: optional project-relative file, directory, or glob targets (empty scans the project).
        :param source_only: if True, run Symfony in source-only mode (reduced coverage).
        :return: structured project diagnostics report dictionary.
        """
        project = self._agent.get_active_project_or_raise()
        project.ls_sync_file_system_changes()
        target_paths = (paths,) if isinstance(paths, str) else tuple(paths)
        report = SymfonyDiagnosticsProvider().check_project(
            Path(project.project_root),
            paths=target_paths,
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
