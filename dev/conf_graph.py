#!/usr/bin/env python3
"""Zero-regex YAML configuration graph loader and validator for dev/conf/."""
from __future__ import annotations

import argparse
from collections import deque
import copy
from dataclasses import dataclass
from functools import lru_cache
import json
from pathlib import Path
from typing import Any


REPO_ROOT = Path(__file__).resolve().parents[1]
CONF_DIR_REL = "dev/conf"
INDEX_REL = "dev/conf/index.yml"


def _parse_scalar(raw: str) -> Any:
    text = raw.strip()
    if text == "" or text in ("null", "~", "Null", "NULL"):
        return None
    if text in ("true", "True", "TRUE"):
        return True
    if text in ("false", "False", "FALSE"):
        return False
    if (text.startswith('"') and text.endswith('"')) or (text.startswith("'") and text.endswith("'")):
        quote = text[0]
        inner = text[1:-1]
        if quote == "'":
            return inner.replace("''", "'")
        return json.loads(text)
    if text == "[]":
        return []
    if text == "{}":
        return {}
    if text.startswith("[") and text.endswith("]"):
        body = text[1:-1].strip()
        if not body:
            return []
        return [_parse_scalar(item) for item in _split_flow_items(body)]
    if text.startswith("{") and text.endswith("}"):
        body = text[1:-1].strip()
        if not body:
            return {}
        out: dict[str, Any] = {}
        for pair in _split_flow_items(body):
            key, sep, val = _split_key_value(pair)
            if not sep:
                raise ValueError(f"Invalid flow mapping entry: {pair!r}")
            out[str(_parse_scalar(key))] = _parse_scalar(val)
        return out
    digits = text[1:] if text.startswith("-") else text
    if digits.isdigit() and (len(digits) == 1 or not digits.startswith("0")):
        return int(text)
    return text


def _split_flow_items(text: str) -> list[str]:
    items: list[str] = []
    buf: list[str] = []
    quote: str | None = None
    depth = 0
    escaped = False
    for ch in text:
        if escaped:
            buf.append(ch)
            escaped = False
            continue
        if quote is not None:
            buf.append(ch)
            if ch == "\\" and quote == '"':
                escaped = True
            elif ch == quote:
                quote = None
            continue
        if ch in ('"', "'"):
            quote = ch
            buf.append(ch)
        elif ch in ("[", "{"):
            depth += 1
            buf.append(ch)
        elif ch in ("]", "}"):
            depth -= 1
            buf.append(ch)
        elif ch == "," and depth == 0:
            items.append("".join(buf).strip())
            buf = []
        else:
            buf.append(ch)
    tail = "".join(buf).strip()
    if tail:
        items.append(tail)
    return items


def _strip_comment(line: str) -> str:
    quote: str | None = None
    escaped = False
    for idx, ch in enumerate(line):
        if escaped:
            escaped = False
            continue
        if quote is not None:
            if ch == "\\" and quote == '"':
                escaped = True
            elif ch == quote:
                quote = None
            continue
        if ch in ('"', "'"):
            quote = ch
        elif ch == "#" and (idx == 0 or line[idx - 1].isspace()):
            return line[:idx].rstrip()
    return line.rstrip()


def _split_key_value(text: str) -> tuple[str, bool, str]:
    quote: str | None = None
    escaped = False
    for idx, ch in enumerate(text):
        if escaped:
            escaped = False
            continue
        if quote is not None:
            if ch == "\\" and quote == '"':
                escaped = True
            elif ch == quote:
                quote = None
            continue
        if ch in ('"', "'"):
            quote = ch
        elif ch == ":" and (idx + 1 == len(text) or text[idx + 1].isspace()):
            return text[:idx].strip(), True, text[idx + 1:].strip()
    return text, False, ""


_BLOCK_SCALAR_STYLES = frozenset({"|", "|-", "|+", ">", ">-", ">+"})


def _extract_anchor(val_raw: str) -> tuple[str | None, str]:
    """Split a leading `&anchor` token from a YAML value, returning `(anchor, rest)`."""
    if not val_raw.startswith("&"):
        return None, val_raw
    pos = 1
    length = len(val_raw)
    while pos < length and not val_raw[pos].isspace():
        pos += 1
    anchor = val_raw[1:pos]
    if not anchor:
        raise ValueError(f"Empty YAML anchor in {val_raw!r}")
    return anchor, val_raw[pos:].strip()


def _parse_yaml_fallback(text: str) -> Any:
    """Pure-Python zero-regex YAML parser supporting dev/conf/ and GitHub Actions workflows.

    Supports mappings, sequences, flow lists/dicts, quoted and plain scalars,
    literal/folded block scalars (`|`, `|-`, `|+`, `>`, `>-`, `>+`) preserving
    `#` lines and blank lines, YAML anchors (`&name`), aliases (`*name`), and
    mapping merge keys (`<<: *name`).
    """
    raw_lines = text.splitlines()
    total_lines = len(raw_lines)
    anchors: dict[str, Any] = {}

    def next_content_line(idx: int) -> tuple[int, int, str] | None:
        while idx < total_lines:
            cleaned = _strip_comment(raw_lines[idx])
            if cleaned.strip():
                indent = len(cleaned) - len(cleaned.lstrip(" "))
                return idx, indent, cleaned[indent:]
            idx += 1
        return None

    def resolve_scalar_or_alias(raw: str) -> Any:
        stripped = raw.strip()
        if stripped.startswith("*"):
            alias_name = stripped[1:].strip()
            if alias_name not in anchors:
                raise ValueError(f"Unknown YAML alias: *{alias_name}")
            return copy.deepcopy(anchors[alias_name])
        return _parse_scalar(stripped)

    def parse_block_scalar(idx: int, parent_indent: int, style: str) -> tuple[str, int]:
        collected: list[tuple[bool, int, str]] = []
        block_indent: int | None = None
        while idx < total_lines:
            raw = raw_lines[idx]
            if not raw.strip():
                collected.append((True, 0, ""))
                idx += 1
                continue
            indent = len(raw) - len(raw.lstrip(" "))
            if indent <= parent_indent:
                break
            if block_indent is None:
                block_indent = indent
            collected.append((False, indent, raw))
            idx += 1

        if block_indent is None:
            return "", idx

        # Trim trailing empty lines while remembering count for `+` keep-chomping.
        trailing_blanks = 0
        while collected and collected[-1][0]:
            collected.pop()
            trailing_blanks += 1

        content_lines: list[str] = []
        for is_blank, _, raw in collected:
            if is_blank:
                content_lines.append("")
            else:
                content_lines.append(raw[block_indent:] if len(raw) >= block_indent else raw.lstrip(" "))

        if style.startswith("|"):
            body = "\n".join(content_lines)
        else:
            # Folded scalar: join single newlines within paragraphs with spaces,
            # preserve blank lines and more-indented lines verbatim.
            chunks: list[str] = []
            for pos, line in enumerate(content_lines):
                if pos == 0:
                    chunks.append(line)
                elif line == "":
                    chunks.append("\n")
                elif content_lines[pos - 1] == "":
                    chunks.append(line)
                elif line.startswith((" ", "\t")) or content_lines[pos - 1].startswith((" ", "\t")):
                    chunks.append("\n" + line)
                else:
                    chunks.append(" " + line)
            body = "".join(chunks)

        if style.endswith("-"):
            return body, idx
        if style.endswith("+"):
            return body + "\n" * (1 + trailing_blanks), idx
        return (body + "\n" if body else ""), idx

    def parse_value(val_raw: str, idx: int, parent_indent: int) -> tuple[Any, int]:
        anchor, rest = _extract_anchor(val_raw)
        if rest in _BLOCK_SCALAR_STYLES:
            value, idx = parse_block_scalar(idx, parent_indent, rest)
        elif rest == "":
            nxt = next_content_line(idx)
            if nxt is not None:
                nxt_idx, nxt_indent, nxt_content = nxt
                is_seq = nxt_content == "-" or nxt_content.startswith("- ")
                if nxt_indent > parent_indent or (is_seq and nxt_indent == parent_indent):
                    value, idx = parse_block(nxt_idx, nxt_indent)
                else:
                    value = None
            else:
                value = None
        else:
            value = resolve_scalar_or_alias(rest)

        if anchor is not None:
            anchors[anchor] = copy.deepcopy(value)
        return value, idx

    def parse_block(idx: int, min_indent: int) -> tuple[Any, int]:
        nxt = next_content_line(idx)
        if nxt is None:
            return None, total_lines
        line_idx, indent, content = nxt
        if indent < min_indent:
            return None, line_idx
        if content == "-" or content.startswith("- "):
            return parse_list(line_idx, indent)
        return parse_mapping(line_idx, indent)

    def parse_list(idx: int, list_indent: int) -> tuple[list[Any], int]:
        items: list[Any] = []
        while True:
            nxt = next_content_line(idx)
            if nxt is None:
                break
            line_idx, indent, content = nxt
            if indent != list_indent or not (content == "-" or content.startswith("- ")):
                break
            rest = content[2:].strip() if content.startswith("- ") else ""
            idx = line_idx + 1
            if not rest:
                follow = next_content_line(idx)
                if follow is not None and follow[1] > list_indent:
                    val, idx = parse_block(follow[0], list_indent + 1)
                    items.append(val)
                else:
                    items.append(None)
                continue
            item_anchor: str | None = None
            if rest.startswith("&"):
                item_anchor, after_anchor = _extract_anchor(rest)
                if not after_anchor:
                    follow = next_content_line(idx)
                    if follow is not None and follow[1] > list_indent:
                        val, idx = parse_block(follow[0], list_indent + 1)
                    else:
                        val = None
                    anchors[item_anchor] = copy.deepcopy(val)
                    items.append(val)
                    continue
                rest = after_anchor
            key, is_kv, val_raw = _split_key_value(rest)
            if is_kv:
                item_indent = list_indent + 2
                entry: dict[str, Any] = {}
                key_name = str(_parse_scalar(key))
                val, idx = parse_value(val_raw, idx, item_indent)
                if key_name == "<<" and isinstance(val, dict):
                    entry.update(val)
                else:
                    entry[key_name] = val
                follow = next_content_line(idx)
                if follow is not None and follow[1] == item_indent and not (follow[2] == "-" or follow[2].startswith("- ")):
                    extra, idx = parse_mapping(follow[0], item_indent)
                    entry.update(extra)
                if item_anchor is not None:
                    anchors[item_anchor] = copy.deepcopy(entry)
                items.append(entry)
            else:
                val = resolve_scalar_or_alias(rest)
                if item_anchor is not None:
                    anchors[item_anchor] = copy.deepcopy(val)
                items.append(val)
        return items, idx

    def parse_mapping(idx: int, map_indent: int) -> tuple[dict[str, Any], int]:
        mapping: dict[str, Any] = {}
        while True:
            nxt = next_content_line(idx)
            if nxt is None:
                break
            line_idx, indent, content = nxt
            if indent != map_indent or content == "-" or content.startswith("- "):
                break
            key, is_kv, val_raw = _split_key_value(content)
            if not is_kv:
                raise ValueError(f"Expected YAML mapping entry at {content!r}")
            key_name = str(_parse_scalar(key))
            idx = line_idx + 1
            val, idx = parse_value(val_raw, idx, map_indent)
            if key_name == "<<" and isinstance(val, dict):
                for mk, mv in val.items():
                    mapping.setdefault(mk, mv)
            else:
                mapping[key_name] = val
        return mapping, idx

    value, _ = parse_block(0, 0)
    return value


def load_yaml(text: str) -> Any:
    """Parse YAML using PyYAML when installed, or the zero-regex pure-Python fallback."""
    try:
        import yaml  # type: ignore[import-untyped]
    except ImportError:
        return _parse_yaml_fallback(text)
    return yaml.safe_load(text)


def load_yaml_file(path: Path) -> Any:
    return load_yaml(path.read_text(encoding="utf-8"))


@dataclass(frozen=True)
class ConfigEdge:
    source: str
    relation: str
    target: str


@dataclass(frozen=True)
class ConfigNode:
    id: str
    path: str
    category: str
    title: str
    description: str
    depends_on: tuple[str, ...]
    consumers: tuple[str, ...]
    enforced_by: tuple[str, ...]
    ci_lanes: tuple[str, ...]
    tags: tuple[str, ...]
    exported: bool
    data: dict[str, Any]


class ConfigGraph:
    """Directed graph over dev/conf/ YAML configuration nodes and repository edges."""

    def __init__(self, repo_root: Path, index_data: dict[str, Any], nodes: dict[str, ConfigNode]):
        self.repo_root = repo_root.resolve()
        self.version = index_data.get("version")
        self.description = str(index_data.get("description") or "")
        self.nodes = nodes
        self._edges = self._build_edges(nodes)

    @staticmethod
    def _build_edges(nodes: dict[str, ConfigNode]) -> tuple[ConfigEdge, ...]:
        edges: list[ConfigEdge] = []
        for node_id in sorted(nodes):
            node = nodes[node_id]
            for dep in node.depends_on:
                edges.append(ConfigEdge(source=node_id, relation="depends_on", target=dep))
            for consumer in node.consumers:
                edges.append(ConfigEdge(source=node_id, relation="consumed_by", target=consumer))
            for enforcer in node.enforced_by:
                edges.append(ConfigEdge(source=node_id, relation="enforced_by", target=enforcer))
            for lane in node.ci_lanes:
                edges.append(ConfigEdge(source=node_id, relation="gated_by", target=lane))
        return tuple(edges)

    def node(self, node_id: str) -> ConfigNode:
        if node_id not in self.nodes:
            raise KeyError(f"Unknown configuration graph node: {node_id!r}")
        return self.nodes[node_id]

    def data(self, node_id: str) -> dict[str, Any]:
        return self.node(node_id).data

    def ref(self, uri: str) -> Any:
        """Resolve `<node_id>#<dot.path>` or `<node_id>` across the config graph."""
        if "#" not in uri:
            return self.data(uri)
        node_id, dot_path = uri.split("#", 1)
        current: Any = self.data(node_id)
        for segment in dot_path.split("."):
            if isinstance(current, dict) and segment in current:
                current = current[segment]
            else:
                raise KeyError(f"Configuration ref {uri!r} missing segment {segment!r}")
        return current

    def by_category(self, category: str) -> list[ConfigNode]:
        return [self.nodes[nid] for nid in sorted(self.nodes) if self.nodes[nid].category == category]

    def by_tag(self, tag: str) -> list[ConfigNode]:
        return [self.nodes[nid] for nid in sorted(self.nodes) if tag in self.nodes[nid].tags]

    def edges(self, relation: str | None = None) -> tuple[ConfigEdge, ...]:
        if relation is None:
            return self._edges
        return tuple(edge for edge in self._edges if edge.relation == relation)

    def dependencies_of(self, node_id: str) -> list[str]:
        """Return transitive dependencies in deterministic BFS order."""
        self.node(node_id)
        visited: list[str] = []
        seen: set[str] = {node_id}
        queue: deque[str] = deque(self.nodes[node_id].depends_on)
        while queue:
            dep = queue.popleft()
            if dep in seen:
                continue
            seen.add(dep)
            visited.append(dep)
            if dep in self.nodes:
                queue.extend(self.nodes[dep].depends_on)
        return visited

    def dependents_of(self, node_id: str) -> list[str]:
        self.node(node_id)
        return sorted(nid for nid, node in self.nodes.items() if node_id in node.depends_on)

    def validate(self) -> list[str]:
        """Validate graph completeness, referential integrity, acyclicity, and archive boundary."""
        errors: list[str] = []
        conf_dir = self.repo_root / CONF_DIR_REL
        indexed_paths: set[str] = set()

        known_lanes: set[str] = set()
        if "conf.ci.lanes" in self.nodes:
            lanes_map = self.nodes["conf.ci.lanes"].data.get("lanes")
            if isinstance(lanes_map, dict):
                known_lanes = set(lanes_map.keys())

        for node_id, node in sorted(self.nodes.items()):
            if not node.path.startswith(CONF_DIR_REL + "/") or not node.path.endswith(".yml"):
                errors.append(f"Node {node_id} path must live under {CONF_DIR_REL}/<category>/*.yml: {node.path}")
            if node.path in indexed_paths:
                errors.append(f"Duplicate configuration path registered in index: {node.path}")
            indexed_paths.add(node.path)
            if node.exported is not False:
                errors.append(f"Node {node_id} must declare exported: false (dev/conf is excluded from shipped archives)")
            expected_prefix = f"{CONF_DIR_REL}/{node.category}/"
            if not node.path.startswith(expected_prefix):
                errors.append(f"Node {node_id} category {node.category!r} does not match path {node.path!r}")
            if not (self.repo_root / node.path).is_file():
                errors.append(f"Node {node_id} file does not exist: {node.path}")
            if not node.consumers:
                errors.append(f"Node {node_id} must declare at least one consumer")
            if not node.enforced_by:
                errors.append(f"Node {node_id} must declare at least one enforcing test")
            for dep in node.depends_on:
                if dep not in self.nodes:
                    errors.append(f"Node {node_id} depends_on unknown node {dep!r}")
            for consumer in node.consumers:
                if not (self.repo_root / consumer).is_file():
                    errors.append(f"Node {node_id} consumer does not exist: {consumer}")
            for enforcer in node.enforced_by:
                if not (self.repo_root / enforcer).is_file():
                    errors.append(f"Node {node_id} enforcing test does not exist: {enforcer}")
            if known_lanes:
                for lane in node.ci_lanes:
                    if lane not in known_lanes:
                        errors.append(f"Node {node_id} references unknown CI lane: {lane!r}")

        # Verify every YAML file under dev/conf/<category>/ is registered in dev/conf/index.yml.
        if conf_dir.is_dir():
            for disk_file in sorted(conf_dir.rglob("*.yml")):
                rel = disk_file.relative_to(self.repo_root).as_posix()
                if rel == INDEX_REL:
                    continue
                if rel not in indexed_paths:
                    errors.append(f"Unindexed configuration file on disk: {rel}")

        # Verify dependency DAG has zero cycles (Kahn's algorithm).
        in_degree: dict[str, int] = {nid: 0 for nid in self.nodes}
        adjacency: dict[str, list[str]] = {nid: [] for nid in self.nodes}
        for nid, node in self.nodes.items():
            for dep in node.depends_on:
                if dep in self.nodes:
                    adjacency[dep].append(nid)
                    in_degree[nid] += 1
        ready = deque(sorted(nid for nid, deg in in_degree.items() if deg == 0))
        visited_count = 0
        while ready:
            cur = ready.popleft()
            visited_count += 1
            for nxt in sorted(adjacency[cur]):
                in_degree[nxt] -= 1
                if in_degree[nxt] == 0:
                    ready.append(nxt)
        if visited_count != len(self.nodes):
            cycle_nodes = sorted(nid for nid, deg in in_degree.items() if deg > 0)
            errors.append(f"Cycle detected in dev/conf dependency graph: {', '.join(cycle_nodes)}")

        return errors


@lru_cache(maxsize=8)
def _load_cached(resolved_root: str) -> ConfigGraph:
    root = Path(resolved_root)
    index_path = root / INDEX_REL
    if not index_path.is_file():
        raise FileNotFoundError(f"Configuration graph index missing: {index_path}")
    index_data = load_yaml_file(index_path)
    if not isinstance(index_data, dict) or not isinstance(index_data.get("nodes"), list):
        raise ValueError(f"Invalid configuration graph index format: {index_path}")

    nodes: dict[str, ConfigNode] = {}
    for entry in index_data["nodes"]:
        if not isinstance(entry, dict) or not isinstance(entry.get("id"), str):
            raise ValueError(f"Malformed node entry in {index_path}: {entry!r}")
        node_id = entry["id"]
        if node_id in nodes:
            raise ValueError(f"Duplicate configuration node id in {index_path}: {node_id!r}")
        rel_path = str(entry.get("path") or "")
        file_path = root / rel_path
        payload: dict[str, Any] = {}
        if file_path.is_file():
            loaded = load_yaml_file(file_path)
            if not isinstance(loaded, dict):
                raise ValueError(f"Configuration node {node_id} ({rel_path}) must decode to a YAML mapping")
            payload = loaded
        nodes[node_id] = ConfigNode(
            id=node_id,
            path=rel_path,
            category=str(entry.get("category") or ""),
            title=str(entry.get("title") or ""),
            description=str(entry.get("description") or ""),
            depends_on=tuple(str(item) for item in (entry.get("depends_on") or [])),
            consumers=tuple(str(item) for item in (entry.get("consumers") or [])),
            enforced_by=tuple(str(item) for item in (entry.get("enforced_by") or [])),
            ci_lanes=tuple(str(item) for item in (entry.get("ci_lanes") or [])),
            tags=tuple(str(item) for item in (entry.get("tags") or [])),
            exported=bool(entry.get("exported", False)),
            data=payload,
        )
    return ConfigGraph(root, index_data, nodes)


def load_config_graph(repo_root: Path | None = None) -> ConfigGraph:
    root = (repo_root or REPO_ROOT).resolve()
    return _load_cached(str(root))


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", type=Path, default=REPO_ROOT, help="Repository root containing dev/conf/")
    parser.add_argument("--validate", action="store_true", help="Validate graph integrity and exit non-zero on error")
    parser.add_argument("--list", action="store_true", help="List registered configuration graph nodes")
    parser.add_argument("--ref", default=None, help="Resolve a node or <node_id>#<dot.path> reference as JSON")
    args = parser.parse_args(argv)

    graph = load_config_graph(args.repo)
    if args.validate:
        errors = graph.validate()
        if errors:
            for err in errors:
                print(f"ERROR: {err}")
            return 1
        print(f"OK: {len(graph.nodes)} config nodes, {len(graph.edges())} edges validated.")
        return 0
    if args.ref is not None:
        print(json.dumps(graph.ref(args.ref), indent=2, sort_keys=True))
        return 0
    for nid, node in sorted(graph.nodes.items()):
        print(f"{nid}\t{node.category}\t{node.path}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
