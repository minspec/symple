"""Symple's registered Serena language backend package.

Keep package import free of Serena imports so host-agnostic modules such as
`symple_serena_backend.freshness` can be imported and tested without Serena.
"""
from __future__ import annotations

from typing import Any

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

BACKEND_KEY = "symple-mago"
EXPECTED_SERVER_KEY = "mago"
EXPECTED_SERVER_MODULE = "serena_mago.server"


def register() -> None:
    from .backend import register as register_backend

    register_backend()


def verify_registered_backend(
    *,
    expected_server_key: str = EXPECTED_SERVER_KEY,
    expected_server_module: str = EXPECTED_SERVER_MODULE,
) -> Any:
    from .backend import verify_registered_backend as verify_backend

    return verify_backend(
        expected_server_key=expected_server_key,
        expected_server_module=expected_server_module,
    )


__all__ = [
    "BACKEND_KEY",
    "EXPECTED_SERVER_KEY",
    "EXPECTED_SERVER_MODULE",
    "PHP_BINARY",
    "PREPARATION_VERIFIER",
    "PROJECT",
    "TRUST_REQUIRED",
    "PreparationGuard",
    "authorize_project_code",
    "is_project_code_authorized",
    "preparation_generation",
    "register",
    "require_project_trust",
    "reset_project_code_authorization",
    "verify_registered_backend",
]
