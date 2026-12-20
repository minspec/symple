"""Host-agnostic PHP and Symfony domain core for Symple (and future Exor adapters)."""
from __future__ import annotations

from .diagnostics import compose_file_diagnostics, is_php_path, is_twig_path
from .freshness import (
    PHP_BINARY,
    PREPARATION_VERIFIER,
    PROJECT,
    TRUST_REQUIRED,
    PreparationGuard,
    authorize_project_code,
    is_project_code_authorized,
    preparation_generation,
    require_project_trust,
    reset_project_code_authorization,
)
from .models import (
    OPERATION_CONTRACTS,
    Diagnostic,
    FileDiagnosticsReport,
    IncompleteAnalysisError,
    OperationContract,
    Position,
    ProviderStatus,
    Range,
    severity_from_name,
)
from .positions import codepoint_to_utf16, convert_range_utf16_to_codepoint, utf16_to_codepoint
from .symfony import (
    EXIT_DIAGNOSTICS,
    EXIT_INVOCATION,
    EXIT_OPERATIONAL,
    EXIT_SUCCESS,
    SYMFONY_LSP_BINARY_DEFAULT,
    SymfonyDiagnosticsProvider,
    is_symfony_workspace,
    normalize_relative_path,
)

__all__ = [
    "EXIT_DIAGNOSTICS",
    "EXIT_INVOCATION",
    "EXIT_OPERATIONAL",
    "EXIT_SUCCESS",
    "OPERATION_CONTRACTS",
    "PHP_BINARY",
    "PREPARATION_VERIFIER",
    "PROJECT",
    "SYMFONY_LSP_BINARY_DEFAULT",
    "TRUST_REQUIRED",
    "Diagnostic",
    "FileDiagnosticsReport",
    "IncompleteAnalysisError",
    "OperationContract",
    "Position",
    "PreparationGuard",
    "ProviderStatus",
    "Range",
    "SymfonyDiagnosticsProvider",
    "authorize_project_code",
    "codepoint_to_utf16",
    "compose_file_diagnostics",
    "convert_range_utf16_to_codepoint",
    "is_php_path",
    "is_project_code_authorized",
    "is_symfony_workspace",
    "is_twig_path",
    "normalize_relative_path",
    "preparation_generation",
    "require_project_trust",
    "reset_project_code_authorization",
    "severity_from_name",
    "utf16_to_codepoint",
]
