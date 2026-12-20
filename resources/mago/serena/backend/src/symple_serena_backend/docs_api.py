"""Live Markdown AST REPL facade (`s.docs`) backed by `symple-php-domain`."""
from __future__ import annotations

from pathlib import Path
from typing import TYPE_CHECKING, Any

from serena.repl.facade import FacadeApi, facade_method

from symple_php_domain.docs import (
    check_doc_links,
    doc_outline,
    doc_references,
    insert_doc_section,
    list_docs,
    read_doc_section,
    replace_doc_section,
    search_docs,
)

if TYPE_CHECKING:
    from serena.agent import SerenaAgent


class DocsApi(FacadeApi):
    """Navigate, search, verify links/anchors, and edit project Markdown docs by heading AST.

    Replaces regex grep and line-number edits on Markdown files with live
    CommonMark-aware section addressing and cross-layer semantic references.
    """

    def __init__(self, agent: "SerenaAgent") -> None:
        super().__init__(
            agent,
            "docs",
            "Live Markdown AST navigation, ranked non-regex search, link/anchor verification, semantic references, and section-addressed editing.",
        )

    @facade_method()
    def list(self) -> dict[str, Any]:
        """List all project Markdown documentation files with titles, section counts, and link counts."""
        project = self._agent.get_active_project_or_raise()
        return list_docs(Path(project.project_root))

    @facade_method()
    def outline(self, relative_path: str) -> dict[str, Any]:
        """
        Return the heading/section tree, slugs, line spans, code spans, and links of a Markdown file.

        :param relative_path: project-relative Markdown file path (e.g. `README.md` or `docs/CONFIGURATION.md`).
        """
        project = self._agent.get_active_project_or_raise()
        return doc_outline(Path(project.project_root), relative_path)

    @facade_method()
    def read_section(
        self,
        relative_path: str,
        heading: str = "",
        include_subsections: bool = True,
    ) -> dict[str, Any]:
        """
        Read a specific Markdown section by heading title or slug (or `path#slug`).

        :param relative_path: project-relative Markdown path (or `path#slug`).
        :param heading: heading title or slug to read.
        :param include_subsections: include nested child headings under the matched section.
        """
        project = self._agent.get_active_project_or_raise()
        return read_doc_section(
            Path(project.project_root),
            relative_path,
            heading,
            include_subsections=include_subsections,
        )

    @facade_method()
    def search(self, query: str, relative_path: str = "", limit: int = 30) -> dict[str, Any]:
        """
        Structured non-regex search across project Markdown docs ranked by heading, code span, link, and body.

        :param query: search term, identifier, or heading phrase.
        :param relative_path: optional single Markdown file filter.
        :param limit: maximum section matches returned (1-200).
        """
        project = self._agent.get_active_project_or_raise()
        return search_docs(
            Path(project.project_root),
            query,
            path=relative_path or None,
            limit=limit,
        )

    @facade_method()
    def check_links(self, relative_path: str = "", broken_only: bool = False) -> dict[str, Any]:
        """
        Verify internal relative Markdown links and `#heading-slug` anchors across project docs.

        :param relative_path: optional single Markdown file to check (empty checks all project docs).
        :param broken_only: when True, return only broken links/anchors.
        """
        project = self._agent.get_active_project_or_raise()
        return check_doc_links(
            Path(project.project_root),
            path=relative_path or None,
            broken_only=broken_only,
        )

    @facade_method()
    def references(self, query: str, limit: int = 50) -> dict[str, Any]:
        """
        Find Markdown sections mentioning a Symfony semantic node ID or identifier.

        :param query: semantic node ID (e.g. `route:app_home`, `service:App\\Contract`) or bare identifier.
        :param limit: maximum doc section references returned (1-200).
        """
        project = self._agent.get_active_project_or_raise()
        return doc_references(Path(project.project_root), query, limit=limit)

    @facade_method(can_edit=True)
    def replace_section(
        self,
        relative_path: str,
        heading: str,
        body: str,
        include_subsections: bool = False,
    ) -> dict[str, Any]:
        """
        Replace the body of a Markdown section addressed by heading title or slug (zero line math).

        :param relative_path: project-relative Markdown path.
        :param heading: exact heading title or slug to update.
        :param body: new Markdown body content placed under the heading.
        :param include_subsections: replace nested child subsections as well (default False preserves subsections).
        """
        project = self._agent.get_active_project_or_raise()
        return replace_doc_section(
            Path(project.project_root),
            relative_path,
            heading,
            body,
            include_subsections=include_subsections,
        )

    @facade_method(can_edit=True)
    def insert_section(
        self,
        relative_path: str,
        heading: str,
        body: str,
        after_heading: str = "",
        level: int | None = None,
    ) -> dict[str, Any]:
        """
        Insert a new Markdown section after an existing heading/slug (or at end of file).

        :param relative_path: project-relative Markdown path.
        :param heading: new section heading title.
        :param body: new section body content.
        :param after_heading: optional anchor heading/slug to insert after (empty appends).
        :param level: optional heading level 1-6 (defaults to anchor heading level or 2).
        """
        project = self._agent.get_active_project_or_raise()
        return insert_doc_section(
            Path(project.project_root),
            relative_path,
            heading,
            body,
            after_heading=after_heading,
            level=level,
        )
