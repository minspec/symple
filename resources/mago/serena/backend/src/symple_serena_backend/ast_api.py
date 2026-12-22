"""Structural AST query REPL facade (`s.ast`) across PHP, Twig, and YAML."""
from __future__ import annotations

from pathlib import Path
from typing import TYPE_CHECKING, Any

from serena.repl.facade import FacadeApi, facade_method

from symple_php_domain.ast_query import query_php_ast, query_twig_ast
from symple_php_domain.config_ast import config_outline, query_yaml_ast
from symple_php_domain.freshness import is_project_code_authorized

if TYPE_CHECKING:
    from serena.agent import SerenaAgent


class AstApi(FacadeApi):
    """Run structural AST queries over PHP, Twig, and YAML files without regex.

    Use `s.ast.php(...)`, `s.ast.twig(...)`, `s.ast.yaml(...)`, and
    `s.ast.config_outline(...)` instead of regex text searches so comments and
    unrelated strings never produce false positives.
    """

    def __init__(self, agent: "SerenaAgent") -> None:
        super().__init__(
            agent,
            "ast",
            "Structural AST queries across PHP (nikic/php-parser), Twig (Twig\\Node), and Symfony YAML config trees (no regex).",
        )

    @facade_method()
    def php(
        self,
        kind: str = "",
        name: str = "",
        attribute: str = "",
        extends: str = "",
        implements: str = "",
        uses_trait: str = "",
        calls: str = "",
        instantiates: str = "",
        path: str = "",
        limit: int = 50,
    ) -> dict[str, Any]:
        """
        Query parsed PHP AST nodes using nikic/php-parser (zero matches inside comments).

        :param kind: class, interface, trait, enum, method, function, attribute, method_call, static_call, new, class_const, or string_literal.
        :param name: substring filter on symbol, callee, or literal name.
        :param attribute: PHP attribute FQCN or short name filter (e.g. `Route`, `IsGranted`, `Entity`).
        :param extends: parent class/interface FQCN or short name filter.
        :param implements: implemented interface FQCN or short name filter.
        :param uses_trait: trait FQCN or short name filter.
        :param calls: method or static call name filter (e.g. `flush`, `dispatch`).
        :param instantiates: `new Class` instantiation filter.
        :param path: optional project-relative file or directory scope (default `src`).
        :param limit: maximum matches returned (1-200).
        """
        project = self._agent.get_active_project_or_raise()
        return query_php_ast(
            Path(project.project_root),
            kind=kind,
            name=name,
            attribute=attribute,
            extends=extends,
            implements=implements,
            uses_trait=uses_trait,
            calls=calls,
            instantiates=instantiates,
            path=path,
            limit=limit,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method()
    def twig(
        self,
        kind: str = "",
        name: str = "",
        path: str = "",
        limit: int = 50,
    ) -> dict[str, Any]:
        """
        Query parsed Twig AST nodes (zero matches inside `{# comments #}`).

        :param kind: block, function, filter, extends, include, import, use, form_theme, component, prop, or variable.
        :param name: substring filter on block, function, filter, template, component, prop, or variable name.
        :param path: optional project-relative template file or directory scope (default `templates`).
        :param limit: maximum matches returned (1-200).
        """
        project = self._agent.get_active_project_or_raise()
        return query_twig_ast(
            Path(project.project_root),
            kind=kind,
            name=name,
            path=path,
            limit=limit,
            trust_project_code=is_project_code_authorized(),
        )

    @facade_method()
    def yaml(
        self,
        key_path: str = "",
        value: str = "",
        path: str = "",
        limit: int = 50,
    ) -> dict[str, Any]:
        """
        Query parsed Symfony YAML configuration trees by dot-path (skips `config/secrets/` and `.env*`).

        :param key_path: dot-path filter with optional `*` segment wildcards (e.g. `framework.messenger.*`).
        :param value: optional value substring filter.
        :param path: optional project-relative YAML file or directory scope (default `config`).
        :param limit: maximum matches returned (1-200).
        """
        project = self._agent.get_active_project_or_raise()
        return query_yaml_ast(
            Path(project.project_root),
            key_path=key_path,
            value=value,
            path=path or None,
            limit=limit,
        )

    @facade_method()
    def config_outline(self, path: str = "") -> dict[str, Any]:
        """
        Return a structured outline of Symfony YAML configuration files with top-level keys and line numbers.

        :param path: optional project-relative YAML file or directory scope (default `config`).
        """
        project = self._agent.get_active_project_or_raise()
        return config_outline(Path(project.project_root), path=path or None)
