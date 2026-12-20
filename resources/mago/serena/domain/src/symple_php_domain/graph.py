"""Freshness-verified Symfony semantic graph query engine.

Reads Symple's prepared `<state_dir>/mago/symfony-graph.dev.json` after
verifying preparation freshness before and after loading, supporting typed node
resolution, multi-hop neighbor traversal, incoming blast-radius impact queries,
and structured node search without regex scanning or cursor offsets.
"""
from __future__ import annotations

from collections import deque
import json
from pathlib import Path
from typing import Any, Sequence

from .container import configured_state_dir
from .docs import doc_references_for_targets
from .freshness import preparation_generation
from .models import IncompleteAnalysisError


VALID_KINDS: frozenset[str] = frozenset({
    "service", "symbol", "route", "template", "event", "command", "message", "attribute",
    "entity", "permission", "form", "component", "config", "parameter",
    "translation", "stimulus", "workflow", "firewall", "env_var", "test",
})
VALID_DIRECTIONS: frozenset[str] = frozenset({"in", "out", "both"})
_KIND_PRIORITY: dict[str, int] = {
    "route": 0,
    "template": 1,
    "component": 2,
    "stimulus": 3,
    "event": 4,
    "command": 5,
    "message": 6,
    "workflow": 7,
    "entity": 8,
    "form": 9,
    "permission": 10,
    "firewall": 11,
    "translation": 12,
    "config": 13,
    "parameter": 14,
    "env_var": 15,
    "attribute": 16,
    "service": 17,
    "symbol": 18,
    "test": 19,
}


def _load_graph_payload(
    workspace_root: Path,
    *,
    trust_project_code: Any = False,
    state_dir: str | None = None,
    php_binary: str | None = None,
    verifier: Path | None = None,
    generation_override: str | None = None,
) -> tuple[
    dict[str, dict[str, Any]],
    list[dict[str, Any]],
    dict[str, Any],
    str,
    bool,
    list[dict[str, Any]],
    list[dict[str, Any]],
]:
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
                "Symfony semantic graph is not prepared. Run vendor/bin/symple prepare --trust-project-code."
            )

    effective_state_dir = state_dir if state_dir is not None else configured_state_dir(root)
    graph_path = root / effective_state_dir / "mago" / "symfony-graph.dev.json"
    if graph_path.is_symlink() or not graph_path.is_file() or graph_path.resolve() != graph_path:
        raise IncompleteAnalysisError(
            "Prepared Symfony semantic graph is missing. Run vendor/bin/symple prepare --trust-project-code."
        )
    if graph_path.stat().st_size > 64 * 1024 * 1024:
        raise IncompleteAnalysisError("Prepared Symfony semantic graph exceeds 64 MiB.")
    data = json.loads(graph_path.read_text(encoding="utf-8"))
    if (
        not isinstance(data, dict)
        or data.get("schema_version") != "1"
        or not isinstance(data.get("nodes"), dict)
        or not isinstance(data.get("edges"), list)
    ):
        raise IncompleteAnalysisError("Prepared Symfony semantic graph has an unsupported schema.")

    if generation_override is None:
        after_generation = preparation_generation(
            root,
            trust_project_code=trust_project_code,
            php_binary=php_binary,
            verifier=verifier,
        )
        if after_generation != generation:
            raise IncompleteAnalysisError(
                "Symfony preparation changed during graph inspection. Repeat after preparation completes."
            )

    sources = data.get("sources") if isinstance(data.get("sources"), dict) else {}
    incomplete_files = [dict(item) for item in data.get("incomplete_files", []) if isinstance(item, dict)]
    dynamic_edges = [dict(item) for item in data.get("dynamic_edges", []) if isinstance(item, dict)]
    graph_complete = data["graph_complete"] if isinstance(data.get("graph_complete"), bool) else not incomplete_files
    return data["nodes"], data["edges"], dict(sources), generation, graph_complete, incomplete_files, dynamic_edges


def _normalize_kind(kind: str | None) -> str:
    if kind is None:
        return ""
    cleaned = kind.strip().lower()
    if cleaned and cleaned not in VALID_KINDS:
        raise ValueError(f"Node kind must be one of: {', '.join(sorted(VALID_KINDS))}.")
    return cleaned


def resolve_graph_candidates(
    nodes: dict[str, dict[str, Any]],
    query: str,
    kind: str | None = None,
) -> tuple[str | None, list[str]]:
    """Pure resolution boundary returning `(primary_id, related_ids)` sorted by `_KIND_PRIORITY`."""
    return _resolve_node_id(nodes, query, _normalize_kind(kind))


def _resolve_node_id(nodes: dict[str, dict[str, Any]], query: str, kind: str) -> tuple[str | None, list[str]]:
    trimmed = query.strip()
    if trimmed in nodes:
        return trimmed, []
    normalized = trimmed.lstrip("\\")
    if normalized in nodes:
        return normalized, []
    lowered = normalized.lower()
    for node_id in nodes:
        if node_id.lower() == lowered:
            return node_id, []

    if kind:
        prefixed = f"{kind}:{normalized}"
        if prefixed in nodes:
            return prefixed, []
        lower_prefixed = prefixed.lower()
        for node_id in nodes:
            if node_id.lower() == lower_prefixed:
                return node_id, []

    candidates: list[str] = []
    for node_id, node in nodes.items():
        node_kind = str(node.get("kind") or "")
        if kind and node_kind != kind:
            continue
        name = str(node.get("name") or "").lstrip("\\")
        cls = node.get("class")
        cls_norm = cls.lstrip("\\") if isinstance(cls, str) else None
        if name.lower() == lowered or (cls_norm is not None and cls_norm.lower() == lowered):
            candidates.append(node_id)

    if not candidates:
        return None, []
    candidates.sort(key=lambda nid: (_KIND_PRIORITY.get(str(nodes[nid].get("kind") or ""), 99), nid))
    return candidates[0], candidates[1:]


def _edge_sort_key(edge: dict[str, Any]) -> tuple[str, str, str, int, int]:
    meta = edge.get("meta") if isinstance(edge.get("meta"), dict) else {}
    line = meta.get("line") if isinstance(meta.get("line"), int) else -1
    position = meta.get("position") if isinstance(meta.get("position"), int) else -1
    return (str(edge.get("from") or ""), str(edge.get("kind") or ""), str(edge.get("to") or ""), line, position)


def graph_summary(
    workspace_root: Path,
    *,
    trust_project_code: Any = False,
    state_dir: str | None = None,
    php_binary: str | None = None,
    verifier: Path | None = None,
    generation_override: str | None = None,
) -> dict[str, Any]:
    nodes, edges, sources, generation, graph_complete, incomplete_files, dynamic_edges = _load_graph_payload(
        workspace_root,
        trust_project_code=trust_project_code,
        state_dir=state_dir,
        php_binary=php_binary,
        verifier=verifier,
        generation_override=generation_override,
    )
    counts_by_kind: dict[str, int] = {}
    for node in nodes.values():
        k = str(node.get("kind") or "unknown")
        counts_by_kind[k] = counts_by_kind.get(k, 0) + 1
    edge_counts: dict[str, int] = {}
    for edge in edges:
        k = str(edge.get("kind") or "unknown")
        edge_counts[k] = edge_counts.get(k, 0) + 1
    return {
        "action": "summary",
        "complete": True,
        "graph_complete": graph_complete,
        "preparation_generation": generation,
        "total_nodes": len(nodes),
        "total_edges": len(edges),
        "counts_by_kind": dict(sorted(counts_by_kind.items())),
        "edge_counts_by_kind": dict(sorted(edge_counts.items())),
        "incomplete_files": incomplete_files,
        "dynamic_edges": dynamic_edges,
        "sources": sources,
    }


def search_graph_nodes(
    workspace_root: Path,
    query: str = "",
    *,
    kind: str | None = None,
    limit: int = 50,
    trust_project_code: Any = False,
    state_dir: str | None = None,
    php_binary: str | None = None,
    verifier: Path | None = None,
    generation_override: str | None = None,
) -> dict[str, Any]:
    norm_kind = _normalize_kind(kind)
    if not isinstance(limit, int) or limit < 1 or limit > 200:
        raise ValueError("Graph limit must be an integer between 1 and 200.")
    nodes, _, sources, generation, graph_complete, incomplete_files, dynamic_edges = _load_graph_payload(
        workspace_root,
        trust_project_code=trust_project_code,
        state_dir=state_dir,
        php_binary=php_binary,
        verifier=verifier,
        generation_override=generation_override,
    )
    needle = query.strip().lstrip("\\").lower()
    matched: list[dict[str, Any]] = []
    counts_by_kind: dict[str, int] = {}
    for node_id in sorted(nodes):
        node = nodes[node_id]
        node_kind = str(node.get("kind") or "")
        if norm_kind and node_kind != norm_kind:
            continue
        if needle:
            haystacks = (
                node_id.lower(),
                str(node.get("name") or "").lower(),
                str(node.get("class") or "").lower(),
                str(node.get("path") or "").lower(),
                str(node.get("file") or "").lower(),
                str(node.get("config_file") or "").lower(),
            )
            if not any(needle in h for h in haystacks if h):
                continue
        counts_by_kind[node_kind] = counts_by_kind.get(node_kind, 0) + 1
        matched.append(dict(node))
    sliced = matched[:limit]
    return {
        "action": "search",
        "query": query.strip(),
        "kind": norm_kind or None,
        "complete": True,
        "graph_complete": graph_complete,
        "incomplete_files_count": len(incomplete_files),
        "dynamic_edges_count": len(dynamic_edges),
        "preparation_generation": generation,
        "total": len(matched),
        "truncated": len(matched) > len(sliced),
        "counts_by_kind": dict(sorted(counts_by_kind.items())),
        "nodes": sliced,
        "sources": sources,
    }


def resolve_graph_node(
    workspace_root: Path,
    query: str,
    *,
    kind: str | None = None,
    include_docs: bool = True,
    trust_project_code: Any = False,
    state_dir: str | None = None,
    php_binary: str | None = None,
    verifier: Path | None = None,
    generation_override: str | None = None,
) -> dict[str, Any]:
    if not isinstance(query, str) or not query.strip():
        raise ValueError("Graph node query must be a non-empty semantic node ID or name.")
    norm_kind = _normalize_kind(kind)
    nodes, edges, sources, generation, graph_complete, incomplete_files, dynamic_edges = _load_graph_payload(
        workspace_root,
        trust_project_code=trust_project_code,
        state_dir=state_dir,
        php_binary=php_binary,
        verifier=verifier,
        generation_override=generation_override,
    )
    resolved_id, related = _resolve_node_id(nodes, query, norm_kind)
    if resolved_id is None:
        return {
            "action": "node",
            "query": query.strip(),
            "found": False,
            "ambiguous": False,
            "candidates": [],
            "complete": True,
            "graph_complete": graph_complete,
            "incomplete_files_count": len(incomplete_files),
            "dynamic_edges": [],
            "doc_references": [],
            "preparation_generation": generation,
            "node": None,
            "outgoing": [],
            "incoming": [],
            "related": related,
            "sources": sources,
        }
    outgoing = [dict(edge) for edge in edges if edge.get("from") == resolved_id]
    incoming = [dict(edge) for edge in edges if edge.get("to") == resolved_id]
    node_dynamic = [dict(d) for d in dynamic_edges if d.get("from") == resolved_id]
    doc_refs = doc_references_for_targets(workspace_root, (resolved_id,)) if include_docs else []
    all_candidates = [resolved_id, *related]
    return {
        "action": "node",
        "query": query.strip(),
        "found": True,
        "ambiguous": len(all_candidates) > 1,
        "candidates": all_candidates,
        "complete": True,
        "graph_complete": graph_complete,
        "incomplete_files_count": len(incomplete_files),
        "dynamic_edges": node_dynamic,
        "doc_references": doc_refs,
        "preparation_generation": generation,
        "node": dict(nodes[resolved_id]),
        "outgoing": outgoing,
        "incoming": incoming,
        "related": related,
        "sources": sources,
    }


def traverse_graph(
    workspace_root: Path,
    query: str,
    *,
    action: str = "neighbors",
    kind: str | None = None,
    direction: str = "both",
    edge_kinds: Sequence[str] = (),
    depth: int | None = None,
    limit: int = 50,
    include_docs: bool = True,
    trust_project_code: Any = False,
    state_dir: str | None = None,
    php_binary: str | None = None,
    verifier: Path | None = None,
    generation_override: str | None = None,
) -> dict[str, Any]:
    if not isinstance(query, str) or not query.strip():
        raise ValueError(f"Graph action {action!r} requires a non-empty semantic node query.")
    norm_kind = _normalize_kind(kind)
    eff_direction = "in" if action == "impact" else direction.strip().lower()
    if eff_direction not in VALID_DIRECTIONS:
        raise ValueError("Graph direction must be one of: in, out, both.")
    eff_depth = depth if depth is not None else (3 if action == "impact" else 1)
    if not isinstance(eff_depth, int) or isinstance(eff_depth, bool) or eff_depth < 1 or eff_depth > 6:
        raise ValueError("Graph depth must be an integer between 1 and 6.")
    if not isinstance(limit, int) or isinstance(limit, bool) or limit < 1 or limit > 200:
        raise ValueError("Graph limit must be an integer between 1 and 200.")

    raw_edge_kinds = (edge_kinds,) if isinstance(edge_kinds, str) else tuple(edge_kinds)
    norm_edge_kinds = sorted({k.strip().lower() for k in raw_edge_kinds if isinstance(k, str) and k.strip()})
    allowed_edges = set(norm_edge_kinds) if norm_edge_kinds else None

    nodes, edges, sources, generation, graph_complete, incomplete_files, dynamic_edges = _load_graph_payload(
        workspace_root,
        trust_project_code=trust_project_code,
        state_dir=state_dir,
        php_binary=php_binary,
        verifier=verifier,
        generation_override=generation_override,
    )
    root_id, related = _resolve_node_id(nodes, query, norm_kind)
    if root_id is None:
        return {
            "action": action,
            "query": query.strip(),
            "direction": eff_direction,
            "depth": eff_depth,
            "edge_kinds": norm_edge_kinds,
            "found": False,
            "ambiguous": False,
            "candidates": [],
            "complete": True,
            "graph_complete": graph_complete,
            "incomplete_files_count": len(incomplete_files),
            "dynamic_edges": [],
            "doc_references": [],
            "preparation_generation": generation,
            "root": None,
            "nodes": [],
            "edges": [],
            "related": related,
            "truncated": False,
            "sources": sources,
        }

    out_adj: dict[str, list[dict[str, Any]]] = {}
    in_adj: dict[str, list[dict[str, Any]]] = {}
    for edge in edges:
        ek = str(edge.get("kind") or "")
        if allowed_edges is not None and ek not in allowed_edges:
            continue
        src = str(edge.get("from") or "")
        dst = str(edge.get("to") or "")
        if not src or not dst:
            continue
        out_adj.setdefault(src, []).append(edge)
        in_adj.setdefault(dst, []).append(edge)

    visited: dict[str, int] = {root_id: 0}
    queue: deque[tuple[str, int]] = deque([(root_id, 0)])
    collected: dict[str, dict[str, Any]] = {}
    truncated = False

    while queue:
        current, dist = queue.popleft()
        if dist >= eff_depth:
            continue
        candidates: list[tuple[dict[str, Any], str]] = []
        if eff_direction in ("out", "both"):
            for edge in out_adj.get(current, ()):
                candidates.append((edge, str(edge["to"])))
        if eff_direction in ("in", "both"):
            for edge in in_adj.get(current, ()):
                candidates.append((edge, str(edge["from"])))
        for edge, nxt in candidates:
            sig = json.dumps(edge, sort_keys=True, separators=(",", ":"))
            if nxt not in visited:
                if len(visited) >= limit:
                    truncated = True
                    continue
                visited[nxt] = dist + 1
                queue.append((nxt, dist + 1))
            if nxt in visited:
                collected[sig] = dict(edge)

    result_nodes = [dict(nodes[nid]) for nid in sorted(visited) if nid in nodes]
    result_edges = sorted(collected.values(), key=_edge_sort_key)
    root_kind = str(nodes[root_id].get("kind") or "")
    relevant_dynamic_kinds = {
        "route": {"references_route"},
        "template": {"renders", "extends", "includes", "imports", "uses_template"},
        "component": {"uses_component"},
        "event": {"dispatches_event"},
        "message": {"dispatches_message"},
    }.get(root_kind, set())
    relevant_dynamic = [
        dict(d)
        for d in dynamic_edges
        if d.get("from") in visited or (eff_direction == "in" and d.get("kind") in relevant_dynamic_kinds)
    ]
    doc_refs = doc_references_for_targets(workspace_root, sorted(visited)) if include_docs else []
    all_candidates = [root_id, *related]
    return {
        "action": action,
        "query": query.strip(),
        "direction": eff_direction,
        "depth": eff_depth,
        "edge_kinds": norm_edge_kinds,
        "found": True,
        "ambiguous": len(all_candidates) > 1,
        "candidates": all_candidates,
        "complete": True,
        "graph_complete": graph_complete,
        "incomplete_files_count": len(incomplete_files),
        "dynamic_edges": relevant_dynamic,
        "doc_references": doc_refs,
        "preparation_generation": generation,
        "root": dict(nodes[root_id]),
        "nodes": result_nodes,
        "edges": result_edges,
        "related": related,
        "truncated": truncated,
        "sources": sources,
    }
