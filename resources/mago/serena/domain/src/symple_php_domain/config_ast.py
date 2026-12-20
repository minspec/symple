"""Live YAML AST outline and dot-path query engine for Symfony configuration.

Uses ruamel.yaml (round-trip line-preserving YAML AST) with PyYAML fallback,
strictly skipping `config/secrets/` and `.env*` files.
"""
from __future__ import annotations

from collections import deque
import json
from pathlib import Path
from typing import Any


_MAX_FILE_BYTES = 2 * 1024 * 1024
_MAX_FILES = 1000
_EXCLUDED_DIRS: frozenset[str] = frozenset({
    ".git",
    "vendor",
    "var",
    "node_modules",
    ".serena",
    ".phpunit.cache",
    "out",
    "_site",
})


def _load_yaml_with_lines(text: str) -> Any:
    try:
        from ruamel.yaml import YAML

        loader = YAML(typ="rt")
        return loader.load(text)
    except ImportError:
        import yaml

        return yaml.safe_load(text)


def _is_excluded(rel: str) -> bool:
    parts = rel.split("/")
    for part in parts:
        if part in _EXCLUDED_DIRS or part.startswith(".env"):
            return True
    return rel == "config/secrets" or rel.startswith("config/secrets/")


def _discover_yaml_files(root: Path, scope: str = "config") -> list[str]:
    trimmed = scope.strip()
    while trimmed.startswith("./"):
        trimmed = trimmed[2:]
    if not trimmed or trimmed == ".":
        rel_scope = ""
    else:
        if trimmed.startswith("/") or "\\" in trimmed or ":" in trimmed or "\x00" in trimmed or ".." in trimmed.split("/"):
            raise ValueError(f"Unsafe YAML scope path: {scope!r}")
        rel_scope = trimmed.rstrip("/")

    base = root if not rel_scope else root / rel_scope
    if not base.exists() or base.is_symlink():
        return []
    resolved = base.resolve()
    if resolved != root and not resolved.is_relative_to(root):
        raise ValueError(f"YAML scope escapes project root: {scope!r}")

    if base.is_file():
        if _is_excluded(rel_scope):
            raise ValueError(f"Excluded path cannot be queried: {rel_scope!r}")
        return [rel_scope] if rel_scope.lower().endswith((".yaml", ".yml")) else []

    files: list[str] = []
    queue: deque[str] = deque([rel_scope])
    while queue and len(files) < _MAX_FILES:
        rel_dir = queue.popleft()
        full_dir = root if not rel_dir else root / rel_dir
        try:
            entries = sorted(full_dir.iterdir(), key=lambda p: p.name)
        except OSError:
            continue
        for entry in entries:
            rel = entry.name if not rel_dir else f"{rel_dir}/{entry.name}"
            if _is_excluded(rel) or entry.is_symlink():
                continue
            if entry.is_dir():
                queue.append(rel)
            elif entry.is_file() and entry.name.lower().endswith((".yaml", ".yml")):
                files.append(rel)
                if len(files) >= _MAX_FILES:
                    break
    files.sort()
    return files


def _matches_dot_path(key_path: str, pattern: str) -> bool:
    lp = key_path.lower()
    lpat = pattern.lower()
    if "*" not in lpat:
        return lp == lpat or lp.startswith(f"{lpat}.") or lpat in lp
    p_segs = lp.split(".")
    pat_segs = lpat.split(".")
    if len(pat_segs) > len(p_segs):
        return False
    for idx, seg in enumerate(pat_segs):
        if seg == "*":
            continue
        if p_segs[idx] != seg:
            return False
    return True


def _value_preview(val: Any) -> str:
    if val is None:
        return "null"
    if isinstance(val, bool):
        return "true" if val else "false"
    if isinstance(val, (int, float)):
        return str(val)
    if isinstance(val, str):
        return val[:157] + "..." if len(val) > 160 else val
    if isinstance(val, list):
        try:
            text = json.dumps(val, ensure_ascii=False)
        except TypeError:
            text = str(val)
        return text[:157] + "..." if len(text) > 160 else text
    if isinstance(val, dict):
        keys = [str(k) for k in list(val.keys())[:8]]
        suffix = ", ..." if len(val) > 8 else ""
        return "{" + ", ".join(keys) + suffix + "}"
    return str(val)


def _key_line(mapping: Any, key: Any) -> int | None:
    lc = getattr(mapping, "lc", None)
    if lc is None:
        return None
    data = getattr(lc, "data", None)
    if isinstance(data, dict) and key in data:
        pos = data[key]
        if isinstance(pos, (list, tuple)) and pos and isinstance(pos[0], int):
            return pos[0] + 1
    return None


def config_outline(workspace_root: Path, *, path: str | None = None) -> dict[str, Any]:
    root = workspace_root.resolve()
    files = _discover_yaml_files(root, path if path and path.strip() else "config")
    outlines: list[dict[str, Any]] = []
    incomplete: list[dict[str, Any]] = []
    for rel in files:
        full = root / rel
        if full.stat().st_size > _MAX_FILE_BYTES:
            continue
        try:
            parsed = _load_yaml_with_lines(full.read_text(encoding="utf-8"))
        except Exception as exc:
            incomplete.append({"file": rel, "kind": "yaml", "reason": str(exc)})
            continue
        if not isinstance(parsed, dict):
            continue
        sections: list[dict[str, Any]] = []
        for k, v in parsed.items():
            key_str = str(k)
            entry: dict[str, Any] = {
                "key": key_str,
                "line": _key_line(parsed, k),
                "type": "mapping" if isinstance(v, dict) else ("list" if isinstance(v, list) else type(v).__name__),
            }
            if isinstance(v, dict):
                entry["keys"] = [str(sk) for sk in list(v.keys())[:25]]
            sections.append(entry)
        outlines.append({"file": rel, "sections": sections})
    return {
        "language": "yaml",
        "complete": not incomplete,
        "files_scanned": len(files),
        "incomplete_files": incomplete,
        "files": outlines,
    }


def query_yaml_ast(
    workspace_root: Path,
    *,
    key_path: str = "",
    value: str = "",
    path: str | None = None,
    limit: int = 50,
) -> dict[str, Any]:
    if not isinstance(limit, int) or limit < 1 or limit > 200:
        raise ValueError("YAML query limit must be between 1 and 200.")
    root = workspace_root.resolve()
    files = _discover_yaml_files(root, path if path and path.strip() else "config")
    key_filter = key_path.strip()
    val_filter = value.strip().lower()
    matches: list[dict[str, Any]] = []
    incomplete: list[dict[str, Any]] = []

    def walk(mapping: dict[Any, Any], rel: str, prefix: str) -> None:
        for k, v in mapping.items():
            seg = str(k)
            kp = f"{prefix}.{seg}" if prefix else seg
            is_map = isinstance(v, dict)
            key_ok = not key_filter or _matches_dot_path(kp, key_filter)
            preview = _value_preview(v)
            val_ok = not val_filter or val_filter in preview.lower()
            if key_ok and val_ok and (not val_filter or not is_map):
                entry: dict[str, Any] = {
                    "file": rel,
                    "key_path": kp,
                    "value_type": "mapping" if is_map else ("list" if isinstance(v, list) else type(v).__name__),
                    "preview": preview,
                }
                ln = _key_line(mapping, k)
                if ln is not None:
                    entry["line"] = ln
                matches.append(entry)
            if is_map:
                walk(v, rel, kp)

    for rel in files:
        full = root / rel
        if full.stat().st_size > _MAX_FILE_BYTES:
            continue
        try:
            parsed = _load_yaml_with_lines(full.read_text(encoding="utf-8"))
        except Exception as exc:
            incomplete.append({"file": rel, "kind": "yaml", "reason": str(exc)})
            continue
        if isinstance(parsed, dict):
            walk(parsed, rel, "")

    matches.sort(key=lambda m: (m["file"], m.get("line") or 0, m["key_path"]))
    sliced = matches[:limit]
    return {
        "language": "yaml",
        "complete": not incomplete,
        "files_scanned": len(files),
        "incomplete_files": incomplete,
        "total": len(matches),
        "truncated": len(matches) > len(sliced),
        "matches": sliced,
    }
