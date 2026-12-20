"""Freshness-verified Symfony DI service/interface binding resolver.

Reads Symple's prepared `.symple/mago/container-reference.dev.json` (honoring
`extra.symple.state-dir`) only after verifying preparation freshness before and
after loading so stale container facts are never served silently.
"""
from __future__ import annotations

import json
from pathlib import Path
from typing import Any

from .freshness import preparation_generation
from .models import (
    IncompleteAnalysisError,
    ServiceBindingReport,
    ServiceConsumer,
    ServiceDependency,
)


def configured_state_dir(workspace_root: Path) -> str:
    composer = workspace_root / "composer.json"
    try:
        if composer.is_symlink() or not composer.is_file() or composer.stat().st_size > 1_048_576:
            return ".symple"
        raw = json.loads(composer.read_text(encoding="utf-8"))["extra"]["symple"]["state-dir"]
    except (OSError, UnicodeError, json.JSONDecodeError, KeyError, TypeError):
        return ".symple"
    if not isinstance(raw, str):
        return ".symple"
    normalized = raw.replace("\\", "/")
    while normalized.startswith("./"):
        normalized = normalized[2:]
    normalized = normalized.rstrip("/")
    if (
        not normalized
        or normalized.startswith("/")
        or ":" in normalized
        or any(ord(ch) < 32 or ord(ch) == 127 for ch in normalized)
        or {"", ".", ".."} & set(normalized.split("/"))
    ):
        return ".symple"
    return normalized


def allow_regex_search(workspace_root: Path) -> bool:
    """Return True only when composer.json explicitly enables extra.symple.allow-regex-search."""
    composer = workspace_root / "composer.json"
    try:
        if composer.is_symlink() or not composer.is_file() or composer.stat().st_size > 1_048_576:
            return False
        raw = json.loads(composer.read_text(encoding="utf-8"))["extra"]["symple"]["allow-regex-search"]
    except (OSError, UnicodeError, json.JSONDecodeError, KeyError, TypeError):
        return False
    return raw is True


def _resolve_alias_chain(
    start_id: str,
    definitions: dict[str, dict[str, Any]],
    aliases: dict[str, str],
) -> tuple[str | None, tuple[str, ...]]:
    chain: list[str] = [start_id]
    current = start_id
    seen: set[str] = {start_id}
    while current not in definitions and current in aliases:
        target = aliases[current]
        if target in seen:
            return None, tuple(chain)
        seen.add(target)
        chain.append(target)
        current = target
    return (current if current in definitions else None), tuple(chain)


def _load_container_reference(workspace_root: Path, state_dir: str) -> dict[str, Any]:
    root = workspace_root.resolve()
    ref_path = root / state_dir / "mago" / "container-reference.dev.json"
    if ref_path.is_symlink() or not ref_path.is_file() or ref_path.resolve() != ref_path:
        raise IncompleteAnalysisError(
            "Prepared Symfony container reference is missing. Run vendor/bin/symple prepare --trust-project-code."
        )
    if ref_path.stat().st_size > 64 * 1024 * 1024:
        raise IncompleteAnalysisError("Prepared Symfony container reference exceeds 64 MiB.")
    data = json.loads(ref_path.read_text(encoding="utf-8"))
    # byte-kitsune/mago-symfony-wiring emits schema_version '2' when no framework hook tags exist and '3' when present.
    if (
        not isinstance(data, dict)
        or data.get("schema_version") not in ("2", "3")
        or not isinstance(data.get("definitions"), dict)
        or not isinstance(data.get("aliases"), dict)
    ):
        raise IncompleteAnalysisError("Prepared Symfony container reference has an unsupported schema.")
    return data


def resolve_service_binding(
    workspace_root: Path,
    query: str,
    *,
    trust_project_code: Any = False,
    state_dir: str | None = None,
    php_binary: str | None = None,
    verifier: Path | None = None,
    generation_override: str | None = None,
) -> ServiceBindingReport:
    """Resolve a service ID, interface alias, or class FQCN from fresh compiled container facts."""
    normalized_query = query.strip().lstrip("\\") if isinstance(query, str) else ""
    if not normalized_query:
        raise ValueError("Service query must be a non-empty service ID, interface, or class name.")

    root = workspace_root.resolve()
    if generation_override is not None:
        generation: str | None = generation_override
    else:
        generation = preparation_generation(
            root,
            trust_project_code=trust_project_code,
            php_binary=php_binary,
            verifier=verifier,
        )
        if generation is None:
            raise IncompleteAnalysisError(
                "Compiled Symfony container reference is not prepared. Run vendor/bin/symple prepare --trust-project-code."
            )

    effective_state_dir = state_dir if state_dir is not None else configured_state_dir(root)
    data = _load_container_reference(root, effective_state_dir)

    if generation_override is None:
        after_generation = preparation_generation(
            root,
            trust_project_code=trust_project_code,
            php_binary=php_binary,
            verifier=verifier,
        )
        if after_generation != generation:
            raise IncompleteAnalysisError(
                "Symfony preparation changed during service binding inspection. Repeat after preparation completes."
            )

    definitions: dict[str, dict[str, Any]] = data["definitions"]
    aliases: dict[str, str] = data["aliases"]

    # Case-insensitive fallback lookup while preserving exact IDs first.
    def find_exact_or_ci(needle: str) -> str | None:
        if needle in definitions or needle in aliases:
            return needle
        lowered = needle.lower()
        for key in definitions:
            if key.lower() == lowered:
                return key
        for key in aliases:
            if key.lower() == lowered:
                return key
        return None

    matched_key = find_exact_or_ci(normalized_query)

    # Also find all service IDs whose concrete class matches the query (e.g. querying a concrete class).
    class_matches = sorted(
        sid
        for sid, defn in definitions.items()
        if isinstance(defn.get("class"), str) and defn["class"].lstrip("\\").lower() == normalized_query.lower()
    )

    if matched_key is None and len(class_matches) == 1:
        matched_key = class_matches[0]

    if matched_key is None:
        return ServiceBindingReport(
            query=normalized_query,
            found=False,
            complete=True,
            preparation_generation=generation,
            matches=tuple(class_matches),
            reason=(
                f"Multiple services share class {normalized_query!r}; select a specific service ID."
                if len(class_matches) > 1
                else f"No compiled service or alias matches {normalized_query!r}."
            ),
        )

    resolved_id, alias_chain = _resolve_alias_chain(matched_key, definitions, aliases)
    defn = definitions.get(resolved_id) if resolved_id is not None else None
    resolved_class = defn.get("class") if isinstance(defn, dict) else None
    raw_tags = defn.get("tags") if isinstance(defn, dict) and isinstance(defn.get("tags"), dict) else {}

    dependencies: list[ServiceDependency] = []
    if isinstance(defn, dict) and isinstance(defn.get("arguments"), list):
        for pos, dep_id in enumerate(defn["arguments"]):
            if not isinstance(dep_id, str) or not dep_id:
                continue
            dep_resolved, _ = _resolve_alias_chain(dep_id, definitions, aliases)
            dep_class = definitions[dep_resolved].get("class") if dep_resolved in definitions else None
            dependencies.append(
                ServiceDependency(
                    position=pos,
                    service_id=dep_id,
                    resolved_service_id=dep_resolved,
                    resolved_class=dep_class,
                )
            )

    # Collect reverse consumers: services injecting the queried ID, any alias in chain, or the resolved concrete ID.
    target_ids = set(alias_chain)
    if resolved_id is not None:
        target_ids.add(resolved_id)
    consumers: list[ServiceConsumer] = []
    for consumer_id, consumer_defn in sorted(definitions.items()):
        args = consumer_defn.get("arguments")
        if not isinstance(args, list):
            continue
        for pos, arg_id in enumerate(args):
            if not isinstance(arg_id, str) or not arg_id:
                continue
            arg_resolved, _ = _resolve_alias_chain(arg_id, definitions, aliases)
            if arg_id in target_ids or (arg_resolved is not None and arg_resolved in target_ids):
                consumers.append(
                    ServiceConsumer(
                        service_id=consumer_id,
                        consumer_class=consumer_defn.get("class"),
                        position=pos,
                        injected_id=arg_id,
                    )
                )

    all_matches = sorted(set(class_matches) | {matched_key} | ({resolved_id} if resolved_id else set()))
    return ServiceBindingReport(
        query=normalized_query,
        found=True,
        complete=True,
        preparation_generation=generation,
        service_id=resolved_id,
        resolved_class=resolved_class,
        alias_chain=alias_chain,
        dependencies=tuple(dependencies),
        tags=dict(raw_tags),
        consumers=tuple(consumers),
        matches=tuple(all_matches),
    )
