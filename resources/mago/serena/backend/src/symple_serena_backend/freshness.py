"""Host-agnostic Symfony preparation verification and freshness guard.

This module intentionally avoids importing Serena so its trust and freshness
contract can be exercised and reused independently of any MCP host.
"""
from __future__ import annotations

import json
from pathlib import Path
import re
import subprocess
from typing import Any, Callable


PROJECT = Path("/app")
PHP_BINARY = "/usr/local/bin/php"
PREPARATION_VERIFIER = Path("/opt/provider/resources/mago/serena/verify-preparation.php")
TRUST_REQUIRED = (
    "This command can execute application code. Review the selected application "
    "and pass --trust-project-code before starting Serena."
)

_UNSET = object()
_PROJECT_CODE_AUTHORIZED = False


def require_project_trust(trust_project_code: Any) -> None:
    if trust_project_code is not True:
        raise RuntimeError(TRUST_REQUIRED)


def authorize_project_code(*, trust_project_code: Any = False) -> None:
    global _PROJECT_CODE_AUTHORIZED
    require_project_trust(trust_project_code)
    _PROJECT_CODE_AUTHORIZED = True


def reset_project_code_authorization() -> None:
    global _PROJECT_CODE_AUTHORIZED
    _PROJECT_CODE_AUTHORIZED = False


def is_project_code_authorized() -> bool:
    return _PROJECT_CODE_AUTHORIZED is True


def preparation_generation(
    project: Path = PROJECT,
    *,
    trust_project_code: Any = False,
    php_binary: str | None = None,
    verifier: Path | None = None,
) -> str | None:
    """Verify prepared artifacts using provider-owned code without loading application PHP."""
    require_project_trust(trust_project_code)
    binary = PHP_BINARY if php_binary is None else php_binary
    verifier_path = PREPARATION_VERIFIER if verifier is None else verifier
    try:
        result = subprocess.run(
            [binary, "-n", str(verifier_path), str(project)],
            cwd=project,
            capture_output=True,
            text=True,
            timeout=60,
        )
    except (OSError, subprocess.TimeoutExpired):
        raise RuntimeError(
            "Cannot verify Symfony graph preparation. Run vendor/bin/symple environment in the application's PHP runtime."
        ) from None
    if result.returncode != 0:
        raise RuntimeError(
            "Symfony graph preparation is stale or unavailable. Run vendor/bin/symple prepare --trust-project-code in the application's PHP runtime."
        )
    try:
        if len(result.stdout) > 4096:
            raise ValueError("Oversized preparation response")
        status = json.loads(result.stdout)
        if not isinstance(status, dict) or not isinstance(status.get("enabled"), bool):
            raise ValueError("Missing preparation state")
        if not status["enabled"]:
            if status.get("fresh") is not False or status.get("generation") is not None:
                raise ValueError("Invalid native preparation state")
            return None
        generation = status.get("generation")
        if status.get("fresh") is not True or not isinstance(generation, str) or not re.fullmatch(r"[0-9a-f]{64}", generation):
            raise ValueError("Missing verified preparation identity")
        return generation
    except (ValueError, TypeError):
        raise RuntimeError(
            "The provider preparation verifier returned an invalid state. Run vendor/bin/symple environment in the application's PHP runtime."
        ) from None


class PreparationGuard:
    """Keep dependency graph queries aligned with verified compiled Symfony state."""

    def __init__(self, check_generation: Callable[[], str | None]) -> None:
        self._check_generation = check_generation
        self._verified_generation: Any = _UNSET

    def invalidate(self) -> None:
        # Verification belongs to the language-server lifetime that served the query.
        # Explicit restarts, including failed ones, must invalidate that association.
        self._verified_generation = _UNSET

    def run_guarded(
        self,
        restart: Callable[[], Any],
        query: Callable[[], Any],
        *,
        validate: Callable[[], Any] | None = None,
    ) -> Any:
        generation = self._check_generation()
        if validate is not None:
            validate()
        if self._verified_generation is _UNSET or self._verified_generation != generation:
            # Establish a verified generation on the first query, including native mode.
            # Workers may have loaded compiled state before that first inspection.
            restart()
            self._verified_generation = generation
        result = query()
        if self._check_generation() != generation:
            raise RuntimeError(
                "Symfony preparation changed during graph inspection. Repeat the query after preparation completes."
            )
        return result
