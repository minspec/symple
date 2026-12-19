"""Registered Serena language backend for Symple's Mago and Symfony provider."""
from __future__ import annotations

from typing import TYPE_CHECKING

from overrides import override
from serena.language_backend import LanguageBackendRegistry
from serena.lsp.lsp_backend import LSPLanguageBackend
from serena.repl.api.lsp_api import LspApi
from serena.repl.facade import Facade
from solidlsp.ls_config import LanguageServerIdLike, LanguageServerRegistry

from .ast_api import AstApi
from .composite_ls import COMPOSITE_SERVER_KEY, SympleCompositeServer
from .docs_api import DocsApi
from .intel_api import IntelApi
from .lsp_api import SympleLspApi
from .symfony_api import SymfonyApi

if TYPE_CHECKING:
    from serena.agent import SerenaAgent
    from serena.repl.facade import ApiScope


BACKEND_KEY = "symple-mago"
EXPECTED_BASE_SERVER_KEY = "mago"
EXPECTED_BASE_SERVER_MODULE = "serena_mago.server"


class SympleMagoLanguageBackend(LSPLanguageBackend):
    """LSP-compatible Serena backend returning Symple's extended lsp and symfony facades.

    Active project state stays on the per-session facade instances rather than
    on this shared singleton backend object.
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
        stats = agent.get_repl_facade_method_usage_stats()
        return [
            Facade.from_api(SympleLspApi(agent), api_scope, stats),
            Facade.from_api(SymfonyApi(agent), api_scope, stats),
            Facade.from_api(DocsApi(agent), api_scope, stats),
            Facade.from_api(AstApi(agent), api_scope, stats),
            Facade.from_api(IntelApi(agent), api_scope, stats),
        ]


def register() -> None:
    LanguageBackendRegistry.get_instance().register(SympleMagoLanguageBackend())


def verify_registered_backend(
    *,
    expected_server_key: str = COMPOSITE_SERVER_KEY,
    expected_base_server_key: str = EXPECTED_BASE_SERVER_KEY,
    expected_base_server_module: str = EXPECTED_BASE_SERVER_MODULE,
) -> tuple[SympleMagoLanguageBackend, LanguageServerIdLike, LanguageServerIdLike]:
    """Fail closed unless unmodified Serena resolves Symple's backend, composite server, and Mago base adapter."""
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
        composite_id = ls_registry.resolve(expected_server_key)
    except ValueError as error:
        raise RuntimeError(f"Symple composite SolidLSP adapter '{expected_server_key}' is not registered") from error
    composite_class = composite_id.get_ls_class()
    if composite_id.get_key() != expected_server_key or composite_class is not SympleCompositeServer:
        raise RuntimeError(
            f"SolidLSP adapter '{expected_server_key}' resolved to unexpected class "
            f"{composite_class.__module__}.{composite_class.__qualname__}"
        )

    try:
        base_id = ls_registry.resolve(expected_base_server_key)
    except ValueError as error:
        raise RuntimeError(f"Base Mago SolidLSP adapter '{expected_base_server_key}' is not registered") from error
    base_class = base_id.get_ls_class()
    if base_id.get_key() != expected_base_server_key or base_class.__module__ != expected_base_server_module:
        raise RuntimeError(
            f"SolidLSP adapter '{expected_base_server_key}' resolved to unexpected class "
            f"{base_class.__module__}.{base_class.__qualname__}"
        )
    return backend, composite_id, base_id
