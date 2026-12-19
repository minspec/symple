"""Composite SolidLSP adapter combining Mago PHP analysis with Symfony Language Tools.

Mago owns PHP document symbols, definitions, location references, PHP rename
edits, and Mago's typed dependency graph (`mago/symbolReferences`). Symfony
Language Tools contributes framework diagnostics across PHP, Twig, YAML, and XML
without fabricating non-PHP document symbols or masking incomplete analysis as
clean.
"""
from __future__ import annotations

from pathlib import Path
from typing import Any

from overrides import override
from serena_mago.server import MagoServer
from solidlsp import ls_types
from solidlsp.ls_config import ExternalLanguageServerId, FilenameMatcher, LanguageServerRegistry
from solidlsp.ls import LSPFileBuffer
from solidlsp.lsp_protocol_handler.lsp_types import DocumentSymbol, SymbolInformation

from symple_php_domain.diagnostics import compose_file_diagnostics, is_php_path
from symple_php_domain.freshness import is_project_code_authorized
from symple_php_domain.models import Diagnostic, DiagnosticsObservation, FileDiagnosticsReport, Position, Range
from symple_php_domain.symfony import SymfonyDiagnosticsProvider


COMPOSITE_SERVER_KEY = "symple-php"


def _ls_diagnostic_to_domain(relative_path: str, raw: ls_types.Diagnostic) -> Diagnostic:
    rng = raw["range"]
    return Diagnostic(
        path=relative_path,
        range=Range(
            start=Position(line=int(rng["start"]["line"]), character=int(rng["start"]["character"])),
            end=Position(line=int(rng["end"]["line"]), character=int(rng["end"]["character"])),
        ),
        severity=int(raw.get("severity", 1)),
        code=raw.get("code"),
        source=str(raw.get("source") or "mago"),
        message=str(raw.get("message") or ""),
        provenance={"provider": str(raw.get("source") or "mago")},
    )


def _domain_diagnostic_to_ls(uri: str, diagnostic: Diagnostic) -> ls_types.Diagnostic:
    item: dict[str, Any] = {
        "uri": uri,
        "severity": diagnostic.severity,
        "message": diagnostic.message,
        "range": diagnostic.range.to_dict(),
        "source": diagnostic.source,
    }
    if diagnostic.code is not None:
        item["code"] = diagnostic.code
    return ls_types.Diagnostic(**item)


class SympleCompositeServer(MagoServer):
    """SolidLSP server owning full-stack PHP/Symfony diagnostics while keeping Mago in charge of PHP structure."""

    def __init__(self, config, repository_root_path, solidlsp_settings) -> None:
        super().__init__(config, repository_root_path, solidlsp_settings)
        self._symfony_provider = SymfonyDiagnosticsProvider()

    @override
    def _request_raw_document_symbols(
        self, relative_file_path: str, file_data: LSPFileBuffer | None
    ) -> list[SymbolInformation] | list[DocumentSymbol] | None:
        if not is_php_path(relative_file_path):
            return None
        return super()._request_raw_document_symbols(relative_file_path, file_data)

    @override
    def request_symbol_at_location(
        self,
        relative_file_path: str,
        line: int,
        column: int,
        include_body: bool = False,
    ) -> ls_types.UnifiedSymbolInformation | None:
        if not is_php_path(relative_file_path):
            return None
        return super().request_symbol_at_location(relative_file_path, line, column, include_body=include_body)

    def _mago_file_diagnostics(self, normalized_path: str) -> DiagnosticsObservation:
        raw = super().request_text_document_diagnostics(
            relative_file_path=normalized_path,
            start_line=0,
            end_line=-1,
            min_severity=4,
        )
        if raw is None:
            return DiagnosticsObservation(
                diagnostics=(),
                completeness="unknown",
                reason="Language server returned no diagnostics publication.",
            )
        return DiagnosticsObservation(
            diagnostics=tuple(_ls_diagnostic_to_domain(normalized_path, item) for item in raw),
            completeness="complete",
        )

    def collect_file_diagnostics_report(
        self,
        relative_file_path: str,
        *,
        source_only: bool = False,
        require_complete: bool = True,
    ) -> FileDiagnosticsReport:
        mago_supplier = self._mago_file_diagnostics if is_php_path(relative_file_path) else None
        return compose_file_diagnostics(
            Path(self.repository_root_path),
            relative_file_path,
            mago_supplier=mago_supplier,
            symfony_provider=self._symfony_provider,
            trust_project_code=is_project_code_authorized(),
            source_only=source_only,
            require_complete=require_complete,
        )

    @override
    def request_text_document_diagnostics(
        self,
        relative_file_path: str,
        start_line: int = 0,
        end_line: int = -1,
        min_severity: int = 4,
    ) -> list[ls_types.Diagnostic]:
        uri = self._validate_text_document_diagnostics_request(relative_file_path, start_line, end_line, min_severity)
        report = self.collect_file_diagnostics_report(relative_file_path, require_complete=True)
        converted = [_domain_diagnostic_to_ls(uri, diagnostic) for diagnostic in report.diagnostics]
        return self._filter_diagnostics(converted, start_line, end_line, min_severity)


def register_language_server() -> None:
    LanguageServerRegistry.get_instance().register(
        ExternalLanguageServerId(
            key=COMPOSITE_SERVER_KEY,
            matcher=FilenameMatcher(".php", ".twig", ".yaml", ".yml", ".xml"),
            implementation=SympleCompositeServer,
            priority=0,
        )
    )
