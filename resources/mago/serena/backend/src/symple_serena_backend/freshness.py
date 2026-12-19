"""Compatibility re-export of the host-agnostic freshness module."""
from __future__ import annotations

import symple_php_domain.freshness as _domain_freshness
from symple_php_domain.freshness import (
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

subprocess = _domain_freshness.subprocess

__all__ = [
    "PHP_BINARY",
    "PREPARATION_VERIFIER",
    "PROJECT",
    "TRUST_REQUIRED",
    "PreparationGuard",
    "authorize_project_code",
    "is_project_code_authorized",
    "preparation_generation",
    "require_project_trust",
    "reset_project_code_authorization",
    "subprocess",
]
