"""Registered Serena language backend for Symple's Mago provider."""
from __future__ import annotations

from typing import TYPE_CHECKING

from overrides import override
from serena.language_backend import LanguageBackendRegistry
from serena.lsp.lsp_backend import LSPLanguageBackend
from serena.repl.api.lsp_api import LspApi
from serena.repl.facade import Facade
from solidlsp.ls_config import LanguageServerIdLike, LanguageServerRegistry

from .lsp_api import SympleLspApi

if TYPE_CHECKING:
    from serena.agent import SerenaAgent
    from serena.repl.facade import ApiScope


BACKEND_KEY = "symple-mago"
EXPECTED_SERVER_KEY = "mago"
EXPECTED_SERVER_MODULE = "serena_mago.server"


class SympleMagoLanguageBackend(LSPLanguageBackend):
    """LSP-compatible Serena backend returning Symple's extended lsp facade.

    Active project state stays on the per-session SympleLspApi instance rather
    than on this shared singleton backend object.
    """

    def __init__(self) -> None:
        super().__init__()
        self._key = BACKEND_KEY

    @override
    def get_key(self) -> str:
        return BACKEND_KEY

    @override
    def is_lsp(self) -> bool:
        return True

    @override
    def create_facades(self, agent: "SerenaAgent", api_scope: "ApiScope") -> list[Facade]:
        return [Facade.from_api(SympleLspApi(agent), api_scope, agent.get_repl_facade_method_usage_stats())]


def register() -> None:
    LanguageBackendRegistry.get_instance().register(SympleMagoLanguageBackend())


def verify_registered_backend(
    *,
    expected_server_key: str = EXPECTED_SERVER_KEY,
    expected_server_module: str = EXPECTED_SERVER_MODULE,
) -> tuple[SympleMagoLanguageBackend, LanguageServerIdLike]:
    """Fail closed unless unmodified Serena resolves Symple's backend and Mago adapter."""
    if hasattr(LspApi, "get_symbol_references"):
        raise RuntimeError("Installed Serena LspApi is unexpectedly patched; expected unmodified Serena")
    registry = LanguageBackendRegistry.get_instance()
    try:
        backend = registry.resolve(BACKEND_KEY)
    except ValueError as error:
        raise RuntimeError(f"Symple Serena language backend '{BACKEND_KEY}' is not registered") from error
    if type(backend) is not SympleMagoLanguageBackend:
        raise RuntimeError(
            f"Serena backend '{BACKEND_KEY}' resolved to unexpected class "
            f"{type(backend).__module__}.{type(backend).__qualname__}"
        )
    if backend.get_key() != BACKEND_KEY or backend.is_lsp() is not True:
        raise RuntimeError(f"Symple Serena backend '{BACKEND_KEY}' failed LSP contract verification")
    ls_registry = LanguageServerRegistry.get_instance()
    try:
        server_id = ls_registry.resolve(expected_server_key)
    except ValueError as error:
        raise RuntimeError(f"Symple SolidLSP adapter '{expected_server_key}' is not registered") from error
    ls_class = server_id.get_ls_class()
    if server_id.get_key() != expected_server_key or ls_class.__module__ != expected_server_module:
        raise RuntimeError(
            f"SolidLSP adapter '{expected_server_key}' resolved to unexpected class "
            f"{ls_class.__module__}.{ls_class.__qualname__}"
        )
    return backend, server_id
