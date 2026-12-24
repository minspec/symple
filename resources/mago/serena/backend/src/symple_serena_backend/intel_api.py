"""Proactive Whole-Application Intelligence & Transactional Refactoring REPL facade (`s.intel`)."""
from __future__ import annotations

from pathlib import Path
from typing import TYPE_CHECKING, Any

from serena.repl.facade import FacadeApi, facade_method

from symple_php_domain.freshness import is_project_code_authorized
from symple_php_domain.intelligence import (
    intel_anomalies,
    intel_briefing,
    intel_calibrate,
    intel_capabilities,
    intel_impact,
    intel_domains,
    intel_drift,
    intel_evolution,
    intel_invariants,
    intel_overlay,
    intel_simulate,
    intel_trace,
    refactor_cross_layer,
)

if TYPE_CHECKING:
    from serena.agent import SerenaAgent


class IntelApi(FacadeApi):
    """Proactive architectural briefing, cross-plane anomaly discovery, pre-flight
    change simulation, temporal evolution deltas, invariant enforcement, and
    AST-verified cross-layer transactional refactoring (`s.intel`).
    """

    def __init__(self, agent: "SerenaAgent") -> None:
        super().__init__(
            agent,
            "intel",
            "Whole-application intelligence (briefing, 12 cross-plane anomalies, domains, traces, pre-flight simulation, evolution ledger, invariants) and AST-verified cross-layer refactoring.",
        )

    @facade_method()
    def briefing(self) -> dict[str, Any]:
        """Return a cold-start architectural briefing: ecosystem profile, bounded contexts, keystones, prioritized anomalies, runtime signals, and evolution delta."""
        project = self._agent.get_active_project_or_raise()
        return intel_briefing(
            Path(project.project_root),
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method()
    def anomalies(self, severity: str = "", category: str = "", limit: int = 50) -> dict[str, Any]:
        """
        Surface unasked cross-plane architectural anomalies (security blind spots, worker-mode stateful service mutations, unhandled messages, dead events, untested keystones, doc drift, cycles, CSP inline styles, undeclared env vars, invariant violations).

        :param severity: optional filter: high, medium, or low.
        :param category: optional anomaly category filter.
        :param limit: maximum anomalies returned (1-200).
        """
        project = self._agent.get_active_project_or_raise()
        return intel_anomalies(
            Path(project.project_root),
            severity=severity,
            category=category,
            limit=limit,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method()
    def domains(self) -> dict[str, Any]:
        """Cluster application nodes into bounded contexts with cohesion metrics and cross-domain coupling edges."""
        project = self._agent.get_active_project_or_raise()
        return intel_domains(
            Path(project.project_root),
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method()
    def trace(self, query: str, depth: int = 6) -> dict[str, Any]:
        """
        Trace full multi-layer execution paths from an entrypoint or node (Route/Command/Message -> Firewall -> Controller/Handler -> Services -> Entities/Events/Workflows -> Templates/Components/Stimulus/Translations -> Tests & Docs).

        :param query: semantic node ID (e.g. `route:app_home`) or symbol name.
        :param depth: maximum trace hop depth (1-6).
        """
        project = self._agent.get_active_project_or_raise()
        return intel_trace(
            Path(project.project_root),
            query,
            depth=depth,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method()
    def simulate(self, targets: str | list[str] | tuple[str, ...], depth: int = 3) -> dict[str, Any]:
        """
        Simulate modifying one or more semantic nodes or project-relative file paths BEFORE editing.

        Returns risk level, impacted layers, exact `required_tests`, untested impacted nodes,
        security impact, affected docs, and dynamic-edge warnings.

        :param targets: comma-separated string or list of semantic node IDs and/or project-relative file paths.
        :param depth: blast-radius traversal depth (1-6).
        """
        project = self._agent.get_active_project_or_raise()
        return intel_simulate(
            Path(project.project_root),
            targets,
            depth=depth,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method()
    def evolution(self, limit: int = 10) -> dict[str, Any]:
        """
        Read the bounded structural evolution ledger (`<state_dir>/mago/evolution-ledger.jsonl`) showing preparation diffs, resolved/new anomalies, ecosystem package changes, and architectural trajectory.

        :param limit: maximum recent snapshots returned (1-100).
        """
        project = self._agent.get_active_project_or_raise()
        return intel_evolution(
            Path(project.project_root),
            limit=limit,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method()
    def invariants(self, check: bool = False) -> dict[str, Any]:
        """
        Evaluate architectural invariants from `<state_dir>/mago/invariants.json` (plus built-in structural gates).

        :param check: when True, sets status='incomplete' if any invariant violation exists.
        """
        project = self._agent.get_active_project_or_raise()
        return intel_invariants(
            Path(project.project_root),
            check=check,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method()
    def capabilities(self) -> dict[str, Any]:
        """List active sources, observers, intelligence actions and refactor planners."""
        project = self._agent.get_active_project_or_raise()
        return intel_capabilities(Path(project.project_root), trust_project_code=is_project_code_authorized())

    @facade_method()
    def impact(self, query: str, depth: int = 3, buffers: dict[str, str] | None = None) -> dict[str, Any]:
        """Follow callers including protocol dependencies in the disk and unsaved buffer view."""
        project = self._agent.get_active_project_or_raise()
        return intel_impact(
            Path(project.project_root),
            query,
            depth=depth,
            buffers=buffers,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method()
    def overlay(self, buffers: dict[str, str] | None = None) -> dict[str, Any]:
        """
        Compose multi-plane WorkspaceModel facts across Buffer, Disk, Compiled, and Runtime planes without touching disk.

        :param buffers: optional mapping of project-relative paths to unsaved in-memory contents.
        """
        project = self._agent.get_active_project_or_raise()
        return intel_overlay(
            Path(project.project_root),
            buffers=buffers,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method()
    def drift(self, buffers: dict[str, str] | None = None) -> dict[str, Any]:
        """
        Detect divergence across Buffer, Disk, Compiled, and Runtime planes without flattening them into forced consensus.

        :param buffers: optional mapping of project-relative paths to unsaved in-memory contents.
        """
        project = self._agent.get_active_project_or_raise()
        return intel_drift(
            Path(project.project_root),
            buffers=buffers,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method()
    def calibrate(self, buffers: dict[str, str] | None = None) -> dict[str, Any]:
        """
        Run Symple's CalibrationHarness across built-in observers under a shared monotonic Budget.

        :param buffers: optional mapping of project-relative paths to unsaved in-memory contents.
        """
        project = self._agent.get_active_project_or_raise()
        return intel_calibrate(
            Path(project.project_root),
            buffers=buffers,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method(can_edit=True)
    def rename_route(
        self,
        old_name: str,
        new_name: str,
        apply: bool = False,
        acknowledge_dynamic: bool = False,
    ) -> dict[str, Any]:
        """
        AST-verified transactional cross-layer route rename across PHP attributes/calls, Twig path()/url(), YAML routes, and Markdown inline code spans. Defaults to dry-run preview (`apply=False`).

        :param old_name: existing Symfony route name.
        :param new_name: new Symfony route name.
        :param apply: set True to write verified edits atomically to disk.
        :param acknowledge_dynamic: permit apply when dynamic route references exist.
        """
        project = self._agent.get_active_project_or_raise()
        return refactor_cross_layer(
            Path(project.project_root),
            "rename-route",
            old_name,
            new_name,
            apply=apply,
            acknowledge_dynamic=acknowledge_dynamic,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method(can_edit=True)
    def rename_template(
        self,
        old_template: str,
        new_template: str,
        apply: bool = False,
        acknowledge_dynamic: bool = False,
    ) -> dict[str, Any]:
        """
        AST-verified transactional cross-layer template rename (and file move) across PHP render/Template attributes, Twig extends/include/embed/import/use/form_theme, YAML form_themes, and Markdown inline code spans. Defaults to dry-run preview (`apply=False`).

        :param old_template: existing logical template path (e.g. `order/show.html.twig`).
        :param new_template: new logical template path (e.g. `billing/order_show.html.twig`).
        :param apply: set True to write verified edits and move the template atomically.
        :param acknowledge_dynamic: permit apply when dynamic template references exist.
        """
        project = self._agent.get_active_project_or_raise()
        return refactor_cross_layer(
            Path(project.project_root),
            "rename-template",
            old_template,
            new_template,
            apply=apply,
            acknowledge_dynamic=acknowledge_dynamic,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method(can_edit=True)
    def rename_parameter(
        self,
        old_name: str,
        new_name: str,
        apply: bool = False,
        acknowledge_dynamic: bool = False,
    ) -> dict[str, Any]:
        """
        AST-verified transactional cross-layer DI parameter rename across PHP #[Autowire]/getParameter/param(), YAML parameters & %param% interpolations, and Markdown inline code spans. Defaults to dry-run preview (`apply=False`).

        :param old_name: existing Symfony container parameter name.
        :param new_name: new Symfony container parameter name.
        :param apply: set True to write verified edits atomically to disk.
        :param acknowledge_dynamic: permit apply when dynamic parameter lookups exist.
        """
        project = self._agent.get_active_project_or_raise()
        return refactor_cross_layer(
            Path(project.project_root),
            "rename-parameter",
            old_name,
            new_name,
            apply=apply,
            acknowledge_dynamic=acknowledge_dynamic,
            trust_project_code=is_project_code_authorized(),
        )
