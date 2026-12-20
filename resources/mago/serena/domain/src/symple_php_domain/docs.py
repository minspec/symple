"""Live CommonMark-aware Markdown AST engine for project documentation.

Provides structured document listing, heading/section outlines, section-addressed
reads and edits, internal link/anchor verification, ranked non-regex search, and
cross-layer semantic references — eliminating regex grep over Markdown docs.
"""
from __future__ import annotations

from collections import deque
from pathlib import Path
from typing import Any, Sequence

from .container import configured_state_dir


_MAX_FILE_BYTES = 2 * 1024 * 1024
_MAX_DOCS = 500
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
_SEMANTIC_KINDS: frozenset[str] = frozenset({
    "service", "symbol", "route", "template", "event", "command", "message",
    "attribute", "entity", "permission", "form", "component", "config", "parameter",
    "translation", "stimulus", "workflow", "firewall", "env_var", "test",
})


def slugify(text: str) -> str:
    clean = text.strip().lower().replace("`", "").replace("*", "").replace("_", "")
    out: list[str] = []
    prev_dash = False
    for ch in clean:
        if ("a" <= ch <= "z") or ("0" <= ch <= "9"):
            out.append(ch)
            prev_dash = False
        elif ch in (" ", "-", "/", "."):
            if out and not prev_dash:
                out.append("-")
                prev_dash = True
    return "".join(out).rstrip("-")


def _detect_opening_fence(line: str) -> tuple[str, int, str] | None:
    trimmed = line.lstrip(" ")
    if len(line) - len(trimmed) > 3 or not trimmed:
        return None
    ch = trimmed[0]
    if ch not in ("`", "~"):
        return None
    length = 0
    while length < len(trimmed) and trimmed[length] == ch:
        length += 1
    if length < 3:
        return None
    info = trimmed[length:].strip()
    if ch == "`" and "`" in info:
        return None
    lang = info.split(" ", 1)[0].lower() if info else ""
    return ch, length, lang


def _is_closing_fence(line: str, char: str, min_len: int) -> bool:
    trimmed = line.lstrip(" ")
    if len(line) - len(trimmed) > 3 or not trimmed or trimmed[0] != char:
        return False
    length = 0
    while length < len(trimmed) and trimmed[length] == char:
        length += 1
    return length >= min_len and trimmed[length:].strip() == ""


def _parse_atx_heading(line: str) -> tuple[int, str] | None:
    trimmed = line.lstrip(" ")
    if len(line) - len(trimmed) > 3 or not trimmed or trimmed[0] != "#":
        return None
    level = 0
    while level < len(trimmed) and trimmed[level] == "#" and level <= 6:
        level += 1
    if level < 1 or level > 6:
        return None
    rest = trimmed[level:]
    if rest and rest[0] not in (" ", "\t"):
        return None
    title = rest.strip()
    rtrimmed = title.rstrip("#")
    if rtrimmed != title and (not rtrimmed or rtrimmed[-1] in (" ", "\t")):
        title = rtrimmed.strip()
    if not title:
        return None
    return level, title


def _parse_setext_underline(line: str) -> int | None:
    trimmed = line.lstrip(" ")
    if len(line) - len(trimmed) > 3:
        return None
    trimmed = trimmed.rstrip()
    if len(trimmed) < 2 or trimmed[0] not in ("=", "-"):
        return None
    if any(ch != trimmed[0] for ch in trimmed):
        return None
    return 1 if trimmed[0] == "=" else 2


def _looks_like_non_setext(line: str) -> bool:
    trimmed = line.lstrip()
    return (
        not trimmed
        or trimmed.startswith(("- ", "* ", "+ ", "> ", "|"))
    )


def _unique_slug(title: str, used_slugs: dict[str, int] | set[str]) -> str:
    base = slugify(title) or "section"
    if base not in used_slugs:
        if isinstance(used_slugs, set):
            used_slugs.add(base)
        else:
            used_slugs[base] = 1
        return base
    suffix = 1
    while f"{base}-{suffix}" in used_slugs:
        suffix += 1
    slug = f"{base}-{suffix}"
    if isinstance(used_slugs, set):
        used_slugs.add(slug)
    else:
        used_slugs[slug] = 1
    return slug


def _find_closing(text: str, start: int, opener: str, closer: str) -> int | None:
    depth = 1
    i = start
    n = len(text)
    while i < n:
        ch = text[i]
        if ch == "\\" and i + 1 < n:
            i += 2
            continue
        if ch == opener:
            depth += 1
        elif ch == closer:
            depth -= 1
            if depth == 0:
                return i
        i += 1
    return None


def _strip_link_title(raw: str) -> str:
    s = raw.strip()
    if not s:
        return ""
    if s[0] == "<":
        end = s.find(">")
        if end != -1:
            return s[1:end]
    for sep in (" ", "\t"):
        idx = s.find(sep)
        if idx != -1:
            s = s[:idx]
    return s


def _classify_link(target: str) -> str:
    low = target.lower()
    if low.startswith(("http://", "https://", "mailto:")):
        return "external"
    if target.startswith("#"):
        return "anchor"
    return "relative"


def _starts_html_comment_block(line: str) -> bool:
    trimmed = line.lstrip(" ")
    return (len(line) - len(trimmed)) <= 3 and trimmed.startswith("<!--")


def _strip_html_comments_from_line(line: str, in_html_comment: bool) -> tuple[str, bool]:
    length = len(line)
    pos = 0
    out: list[str] = []
    while pos < length:
        if in_html_comment:
            end = line.find("-->", pos)
            if end == -1:
                return "".join(out), True
            in_html_comment = False
            pos = end + 3
            continue
        if line[pos] == "`":
            ticks = 1
            while pos + ticks < length and line[pos + ticks] == "`":
                ticks += 1
            delim = "`" * ticks
            end = line.find(delim, pos + ticks)
            if end != -1:
                out.append(line[pos:end + ticks])
                pos = end + ticks
                continue
            out.append(line[pos:pos + ticks])
            pos += ticks
            continue
        if line.startswith("<!--", pos):
            in_html_comment = True
            pos += 4
            continue
        out.append(line[pos])
        pos += 1
    return "".join(out), in_html_comment


def _collect_reference_definitions(lines: list[str]) -> dict[str, str]:
    defs: dict[str, str] = {}
    in_fence = False
    fence_char = ""
    fence_len = 0
    in_html_comment = False
    for line in lines:
        if in_fence:
            if _is_closing_fence(line, fence_char, fence_len):
                in_fence = False
            continue
        if not in_html_comment:
            fence = _detect_opening_fence(line)
            if fence is not None:
                in_fence = True
                fence_char, fence_len, _ = fence
                continue
        started_in_comment = in_html_comment
        starts_comment_block = (not started_in_comment) and _starts_html_comment_block(line)
        visible_line, in_html_comment = _strip_html_comments_from_line(line, in_html_comment)
        if started_in_comment or starts_comment_block:
            continue
        trimmed = visible_line.lstrip()
        if not trimmed.startswith("["):
            continue
        close = trimmed.find("]:")
        if close <= 1:
            continue
        label = trimmed[1:close].strip().lower()
        rest = trimmed[close + 2:].strip()
        if not label or not rest:
            continue
        url = rest.split(" ", 1)[0].strip("<>")
        if url:
            defs[label] = url
    return defs


def _extract_section_inline(
    body_lines: list[str],
    base_line: int,
    section_slug: str,
    ref_defs: dict[str, str],
) -> tuple[list[dict[str, Any]], list[str], list[str]]:
    links: list[dict[str, Any]] = []
    code_spans: set[str] = set()
    fenced_langs: set[str] = set()
    in_fence = False
    fence_char = ""
    fence_len = 0
    in_html_comment = False

    for offset, line in enumerate(body_lines):
        line_no = base_line + offset
        if in_fence:
            if _is_closing_fence(line, fence_char, fence_len):
                in_fence = False
                fence_char = ""
                fence_len = 0
            continue
        if not in_html_comment:
            fence = _detect_opening_fence(line)
            if fence is not None:
                in_fence = True
                fence_char, fence_len, lang = fence
                if lang:
                    fenced_langs.add(lang)
                continue
        line, in_html_comment = _strip_html_comments_from_line(line, in_html_comment)
        if not line:
            continue

        n = len(line)
        i = 0
        while i < n:
            ch = line[i]
            if ch == "`":
                ticks = 1
                while i + ticks < n and line[i + ticks] == "`":
                    ticks += 1
                delim = "`" * ticks
                end = line.find(delim, i + ticks)
                if end != -1:
                    span = line[i + ticks:end].strip()
                    if span:
                        code_spans.add(span)
                    i = end + ticks
                    continue
                i += ticks
                continue

            if ch == "[" and (i == 0 or line[i - 1] != "!"):
                close_b = _find_closing(line, i + 1, "[", "]")
                if close_b is not None and close_b + 1 < n:
                    label = line[i + 1:close_b]
                    nxt = line[close_b + 1]
                    if nxt == "(":
                        close_p = _find_closing(line, close_b + 2, "(", ")")
                        if close_p is not None:
                            target = _strip_link_title(line[close_b + 2:close_p])
                            if target:
                                links.append({
                                    "label": label,
                                    "target": target,
                                    "kind": _classify_link(target),
                                    "line": line_no,
                                    "section_slug": section_slug,
                                })
                            i = close_p + 1
                            continue
                    elif nxt == "[":
                        close_r = line.find("]", close_b + 2)
                        if close_r != -1:
                            ref_key = line[close_b + 2:close_r].strip().lower() or label.strip().lower()
                            if ref_key in ref_defs:
                                target = ref_defs[ref_key]
                                links.append({
                                    "label": label,
                                    "target": target,
                                    "kind": _classify_link(target),
                                    "line": line_no,
                                    "section_slug": section_slug,
                                })
                            i = close_r + 1
                            continue
            i += 1

    return links, sorted(code_spans), sorted(fenced_langs)


def parse_markdown(rel: str, raw: str) -> dict[str, Any]:
    normalized = raw.replace("\r\n", "\n").replace("\r", "\n")
    if normalized.endswith("\n"):
        normalized = normalized[:-1]
    lines = normalized.split("\n") if normalized else []
    line_count = len(lines)
    ref_defs = _collect_reference_definitions(lines)

    start_idx = 0
    if line_count >= 2 and lines[0].strip() == "---":
        for i in range(1, line_count):
            if lines[i].strip() in ("---", "..."):
                start_idx = i + 1
                break

    headings: list[dict[str, Any]] = []
    slug_counts: dict[str, int] = {}
    in_fence = False
    fence_char = ""
    fence_len = 0
    in_html_comment = False
    i = start_idx
    while i < line_count:
        line = lines[i]
        if in_fence:
            if _is_closing_fence(line, fence_char, fence_len):
                in_fence = False
                fence_char = ""
                fence_len = 0
            i += 1
            continue
        if not in_html_comment:
            fence = _detect_opening_fence(line)
            if fence is not None:
                in_fence = True
                fence_char, fence_len, _ = fence
                i += 1
                continue

        started_in_comment = in_html_comment
        starts_comment_block = (not started_in_comment) and _starts_html_comment_block(line)
        visible_line, in_html_comment = _strip_html_comments_from_line(line, in_html_comment)
        if started_in_comment or starts_comment_block:
            i += 1
            continue

        atx = _parse_atx_heading(visible_line)
        if atx is not None:
            level, title = atx
            headings.append({
                "level": level,
                "title": title,
                "slug": _unique_slug(title, slug_counts),
                "start_line": i + 1,
                "content_start_line": i + 2,
            })
            i += 1
            continue

        if (not in_html_comment) and i + 1 < line_count and visible_line.strip():
            setext = _parse_setext_underline(lines[i + 1])
            if setext is not None and not _looks_like_non_setext(visible_line):
                title = visible_line.strip()
                headings.append({
                    "level": setext,
                    "title": title,
                    "slug": _unique_slug(title, slug_counts),
                    "start_line": i + 1,
                    "content_start_line": i + 3,
                })
                i += 2
                continue
        i += 1

    if not headings:
        stem = Path(rel).stem
        headings.append({
            "level": 1,
            "title": stem,
            "slug": slugify(stem) or "document",
            "start_line": max(1, start_idx + 1),
            "content_start_line": max(1, start_idx + 1),
        })

    sections: list[dict[str, Any]] = []
    all_links: list[dict[str, Any]] = []
    stack: list[tuple[int, str]] = []
    total_h = len(headings)

    for idx, cur in enumerate(headings):
        while stack and stack[-1][0] >= cur["level"]:
            stack.pop()
        stack.append((cur["level"], cur["title"]))
        heading_path = [item[1] for item in stack]

        end_line = headings[idx + 1]["start_line"] - 1 if idx + 1 < total_h else line_count
        subtree_end = line_count
        for nxt in range(idx + 1, total_h):
            if headings[nxt]["level"] <= cur["level"]:
                subtree_end = headings[nxt]["start_line"] - 1
                break

        body_lines = (
            lines[cur["content_start_line"] - 1:end_line]
            if end_line >= cur["content_start_line"]
            else []
        )
        sec_links, code_spans, fenced_langs = _extract_section_inline(
            body_lines, cur["content_start_line"], cur["slug"], ref_defs
        )
        all_links.extend(sec_links)
        sections.append({
            "slug": cur["slug"],
            "level": cur["level"],
            "title": cur["title"],
            "heading_path": heading_path,
            "start_line": cur["start_line"],
            "content_start_line": cur["content_start_line"],
            "end_line": max(cur["start_line"], end_line),
            "subtree_end_line": max(cur["start_line"], subtree_end),
            "body": "\n".join(body_lines),
            "links": sec_links,
            "code_spans": code_spans,
            "fenced_languages": fenced_langs,
        })

    return {
        "path": rel,
        "title": sections[0]["title"] if sections else Path(rel).stem,
        "line_count": line_count,
        "lines": lines,
        "sections": sections,
        "links": all_links,
    }


def _state_top(root: Path) -> str:
    return configured_state_dir(root).split("/", 1)[0]


def _normalize_doc_path(root: Path, path: str) -> str:
    if not isinstance(path, str) or not path.strip():
        raise ValueError("Specify a project-relative Markdown file path (e.g. README.md or docs/CONFIGURATION.md).")
    trimmed = path.strip()
    while trimmed.startswith("./"):
        trimmed = trimmed[2:]
    if (
        not trimmed
        or trimmed.startswith("/")
        or "\\" in trimmed
        or ":" in trimmed
        or "\x00" in trimmed
        or ".." in trimmed.split("/")
    ):
        raise ValueError(f"Unsafe Markdown document path: {path!r}")
    if not trimmed.lower().endswith(".md"):
        raise ValueError(f"Only Markdown (.md) project files are supported: {trimmed!r}")
    first = trimmed.split("/", 1)[0]
    if first == _state_top(root) or first in _EXCLUDED_DIRS:
        raise ValueError(f"Excluded path cannot be accessed via docs API: {trimmed!r}")
    return trimmed


def _parse_file(root: Path, rel: str) -> dict[str, Any] | None:
    full = root / rel
    if full.is_symlink() or not full.is_file():
        return None
    resolved = full.resolve()
    if not resolved.is_relative_to(root):
        return None
    try:
        if resolved.stat().st_size > _MAX_FILE_BYTES:
            return None
        raw = resolved.read_text(encoding="utf-8")
    except (OSError, UnicodeError):
        return None
    return parse_markdown(rel, raw)


def _discover_doc_paths(root: Path) -> list[str]:
    excluded = set(_EXCLUDED_DIRS) | {_state_top(root)}
    docs: list[str] = []
    queue: deque[str] = deque([""])
    while queue and len(docs) < _MAX_DOCS:
        rel_dir = queue.popleft()
        full_dir = root if not rel_dir else root / rel_dir
        try:
            entries = sorted(full_dir.iterdir(), key=lambda p: p.name)
        except OSError:
            continue
        for entry in entries:
            name = entry.name
            if name in excluded or entry.is_symlink():
                continue
            rel = name if not rel_dir else f"{rel_dir}/{name}"
            if entry.is_dir():
                queue.append(rel)
            elif entry.is_file() and name.lower().endswith(".md"):
                docs.append(rel)
                if len(docs) >= _MAX_DOCS:
                    break
    docs.sort()
    return docs


def _resolve_section(sections: list[dict[str, Any]], query: str, *, strict: bool = False) -> dict[str, Any] | None:
    trimmed = query.strip().lstrip("#")
    if not trimmed:
        raise ValueError("Section query must be a non-empty heading title or slug.")
    lower = trimmed.lower()
    slug_q = slugify(trimmed)
    # Pass 1: exact case-sensitive slug match always uniquely addresses one section.
    for sec in sections:
        if sec["slug"] == trimmed:
            return sec
    # Pass 2: exact title match; fail closed under strict mode when duplicate titles exist.
    exact_titles = [sec for sec in sections if sec["title"].lower() == lower]
    if len(exact_titles) == 1:
        return exact_titles[0]
    if strict and len(exact_titles) > 1:
        slugs = ", ".join(sec["slug"] for sec in exact_titles)
        raise ValueError(f"Ambiguous section {query!r} matched {len(exact_titles)} headings ({slugs}). Pass an exact slug.")
    if exact_titles:
        return exact_titles[0]
    # Pass 3: case-insensitive / slugified exact slug match.
    for sec in sections:
        if sec["slug"].lower() == lower or (slug_q and sec["slug"].lower() == slug_q):
            return sec
    partials = [
        sec for sec in sections
        if lower in sec["title"].lower() or lower in sec["slug"].lower()
    ]
    if len(partials) == 1:
        return partials[0]
    if strict and len(partials) > 1:
        slugs = ", ".join(sec["slug"] for sec in partials)
        raise ValueError(f"Ambiguous section {query!r} matched {len(partials)} headings ({slugs}). Pass an exact slug.")
    return partials[0] if partials else None


def _split_path_anchor(path: str, heading: str) -> tuple[str, str]:
    if not heading.strip() and "#" in path:
        p, h = path.split("#", 1)
        return p, h
    return path, heading


def _semantic_tokens(target: str) -> list[str]:
    trimmed = target.strip()
    if not trimmed:
        return []
    raw_tokens = [trimmed]
    if ":" in trimmed:
        kind, name = trimmed.split(":", 1)
        if kind in _SEMANTIC_KINDS:
            raw_tokens.append(name)
            if kind == "config" and "#" in name:
                cfg_file, cfg_key = name.split("#", 1)
                raw_tokens.append(cfg_file)
                if cfg_key:
                    raw_tokens.append(cfg_key)
            if kind == "translation" and ":" in name:
                _, tr_key = name.split(":", 1)
                if tr_key:
                    raw_tokens.append(tr_key)
            if "::" in name:
                cls, meth = name.split("::", 1)
                raw_tokens.append(cls)
                if "\\" in cls:
                    raw_tokens.append(f"{cls.rsplit('\\', 1)[1]}::{meth}")
            elif "\\" in name:
                short = name.rsplit("\\", 1)[1]
                if len(short) >= 4:
                    raw_tokens.append(short)
    dedup: dict[str, str] = {}
    for tok in raw_tokens:
        cleaned = tok.strip().lstrip("\\")
        if len(cleaned) >= 3:
            dedup[cleaned.lower()] = cleaned
    return list(dedup.values())


def _section_matches_tokens(section: dict[str, Any], tokens: list[str]) -> str | None:
    title_low = section["title"].lower()
    for tok in tokens:
        needle = tok.lower()
        if needle in title_low:
            return "heading"
        for span in section["code_spans"]:
            if needle in span.lower():
                return "code_span"
        for link in section["links"]:
            if needle in link["target"].lower():
                return "link"
    body_low = section["body"].lower()
    for tok in tokens:
        if len(tok) >= 5 and tok.lower() in body_low:
            return "body"
    return None


def doc_references_for_targets(workspace_root: Path, targets: Sequence[str], *, limit: int = 30) -> list[dict[str, Any]]:
    root = workspace_root.resolve()
    tokens_by_target = {t: toks for t in targets if (toks := _semantic_tokens(t))}
    if not tokens_by_target:
        return []
    hits: list[dict[str, Any]] = []
    for rel in _discover_doc_paths(root):
        parsed = _parse_file(root, rel)
        if parsed is None:
            continue
        for sec in parsed["sections"]:
            matched: list[str] = []
            reasons: set[str] = set()
            for target, toks in tokens_by_target.items():
                reason = _section_matches_tokens(sec, toks)
                if reason is not None:
                    matched.append(target)
                    reasons.add(reason)
            if not matched:
                continue
            matched.sort()
            hits.append({
                "file": rel,
                "slug": sec["slug"],
                "title": sec["title"],
                "heading_path": sec["heading_path"],
                "start_line": sec["start_line"],
                "end_line": sec["end_line"],
                "matched_targets": matched,
                "match_kinds": sorted(reasons),
            })
    hits.sort(key=lambda item: (-len(item["matched_targets"]), item["file"], item["start_line"]))
    return hits[: max(1, min(200, limit))]


def list_docs(workspace_root: Path) -> dict[str, Any]:
    root = workspace_root.resolve()
    documents: list[dict[str, Any]] = []
    for rel in _discover_doc_paths(root):
        parsed = _parse_file(root, rel)
        if parsed is None:
            continue
        documents.append({
            "path": rel,
            "title": parsed["title"],
            "lines": parsed["line_count"],
            "section_count": len(parsed["sections"]),
            "link_count": len(parsed["links"]),
        })
    return {
        "action": "list",
        "total": len(documents),
        "documents": documents,
    }


def doc_outline(workspace_root: Path, relative_path: str) -> dict[str, Any]:
    root = workspace_root.resolve()
    rel = _normalize_doc_path(root, relative_path)
    parsed = _parse_file(root, rel)
    if parsed is None:
        raise ValueError(f"Markdown document not found or unreadable: {rel}")
    sections = [
        {
            "slug": s["slug"],
            "level": s["level"],
            "title": s["title"],
            "heading_path": s["heading_path"],
            "start_line": s["start_line"],
            "end_line": s["end_line"],
            "subtree_end_line": s["subtree_end_line"],
            "link_count": len(s["links"]),
            "code_spans": s["code_spans"],
            "fenced_languages": s["fenced_languages"],
        }
        for s in parsed["sections"]
    ]
    return {
        "action": "outline",
        "path": rel,
        "title": parsed["title"],
        "lines": parsed["line_count"],
        "sections": sections,
        "links": parsed["links"],
    }


def read_doc_section(
    workspace_root: Path,
    relative_path: str,
    heading: str = "",
    *,
    include_subsections: bool = True,
) -> dict[str, Any]:
    root = workspace_root.resolve()
    path_part, heading_part = _split_path_anchor(relative_path, heading)
    rel = _normalize_doc_path(root, path_part)
    parsed = _parse_file(root, rel)
    if parsed is None:
        raise ValueError(f"Markdown document not found or unreadable: {rel}")
    section = _resolve_section(parsed["sections"], heading_part)
    if section is None:
        return {
            "action": "section",
            "path": rel,
            "query": heading_part,
            "found": False,
            "section": None,
            "available_slugs": [s["slug"] for s in parsed["sections"]],
        }
    end_line = section["subtree_end_line"] if include_subsections else section["end_line"]
    content = "\n".join(parsed["lines"][section["start_line"] - 1:end_line])
    return {
        "action": "section",
        "path": rel,
        "query": heading_part,
        "found": True,
        "include_subsections": include_subsections,
        "section": {
            "slug": section["slug"],
            "level": section["level"],
            "title": section["title"],
            "heading_path": section["heading_path"],
            "start_line": section["start_line"],
            "end_line": end_line,
            "links": section["links"],
            "code_spans": section["code_spans"],
            "content": content,
        },
    }


def search_docs(
    workspace_root: Path,
    query: str,
    *,
    path: str | None = None,
    limit: int = 30,
) -> dict[str, Any]:
    if not isinstance(query, str) or not query.strip():
        raise ValueError("Docs search requires a non-empty query string.")
    if not isinstance(limit, int) or limit < 1 or limit > 200:
        raise ValueError("Docs search limit must be between 1 and 200.")
    root = workspace_root.resolve()
    trimmed = query.strip()
    docs = [_normalize_doc_path(root, path)] if path and path.strip() else _discover_doc_paths(root)

    needle = trimmed.lower()
    needle_slug = slugify(trimmed)
    terms = [t for t in trimmed.lower().replace("\t", " ").replace("\n", " ").split(" ") if t]
    matches: list[dict[str, Any]] = []

    for rel in docs:
        parsed = _parse_file(root, rel)
        if parsed is None:
            continue
        for sec in parsed["sections"]:
            score = 0
            match_kind = ""
            excerpt = ""
            title_low = sec["title"].lower()
            slug_low = sec["slug"].lower()

            if slug_low == needle or (needle_slug and slug_low == needle_slug) or title_low == needle:
                score, match_kind, excerpt = 100, "heading_exact", sec["title"]
            elif needle in title_low or needle in slug_low:
                score, match_kind, excerpt = 80, "heading", sec["title"]
            else:
                for span in sec["code_spans"]:
                    sl = span.lower()
                    if sl == needle:
                        score, match_kind, excerpt = 70, "code_span_exact", f"`{span}`"
                        break
                    if score < 55 and needle in sl:
                        score, match_kind, excerpt = 55, "code_span", f"`{span}`"
            if score < 50:
                for link in sec["links"]:
                    if needle in link["target"].lower() or needle in link["label"].lower():
                        score, match_kind, excerpt = 50, "link", f"[{link['label']}]({link['target']})"
                        break
            if score == 0:
                body_low = sec["body"].lower()
                phrase_hit = needle in body_low
                terms_hit = not phrase_hit and len(terms) > 1 and all(t in body_low for t in terms)
                if phrase_hit or terms_hit:
                    score = 35 if phrase_hit else 25
                    match_kind = "body" if phrase_hit else "body_terms"
                    look = needle if phrase_hit else terms[0]
                    for line in sec["body"].splitlines():
                        t = line.strip()
                        if t and look in t.lower():
                            excerpt = t[:177] + "..." if len(t) > 180 else t
                            break
            if score > 0:
                matches.append({
                    "path": rel,
                    "slug": sec["slug"],
                    "title": sec["title"],
                    "heading_path": sec["heading_path"],
                    "start_line": sec["start_line"],
                    "end_line": sec["end_line"],
                    "match_kind": match_kind,
                    "score": score,
                    "excerpt": excerpt,
                })

    matches.sort(key=lambda m: (-m["score"], m["path"], m["start_line"]))
    sliced = matches[:limit]
    return {
        "action": "search",
        "query": trimmed,
        "path_filter": docs[0] if path and path.strip() else None,
        "total": len(matches),
        "truncated": len(matches) > len(sliced),
        "matches": sliced,
    }


def _resolve_relative_link(base_dir: str, file_part: str) -> str | None:
    if file_part.startswith("/") or "\\" in file_part:
        return None
    parts = [] if base_dir in ("", ".") else base_dir.split("/")
    for seg in file_part.split("/"):
        if seg in ("", "."):
            continue
        if seg == "..":
            if not parts:
                return None
            parts.pop()
            continue
        parts.append(seg)
    return "/".join(parts)


def check_doc_links(
    workspace_root: Path,
    *,
    path: str | None = None,
    broken_only: bool = False,
) -> dict[str, Any]:
    root = workspace_root.resolve()
    parsed_cache: dict[str, dict[str, Any]] = {}
    for rel in _discover_doc_paths(root):
        parsed = _parse_file(root, rel)
        if parsed is not None:
            parsed_cache[rel] = parsed

    target_docs = [_normalize_doc_path(root, path)] if path and path.strip() else list(parsed_cache)
    results: list[dict[str, Any]] = []
    broken_count = 0

    for rel in target_docs:
        parsed = parsed_cache.get(rel) or _parse_file(root, rel)
        if parsed is None:
            continue
        base_dir = str(Path(rel).parent).replace("\\", "/")
        for link in parsed["links"]:
            if link["kind"] == "external":
                if not broken_only:
                    results.append({**link, "file": rel, "valid": True, "reason": None})
                continue
            target = link["target"]
            if "#" in target:
                file_part, anchor = target.split("#", 1)
            else:
                file_part, anchor = target, ""
            target_file = rel
            valid = True
            reason: str | None = None
            if file_part:
                resolved_rel = _resolve_relative_link(base_dir, file_part)
                if resolved_rel is None:
                    valid = False
                    reason = "Link escapes project root."
                else:
                    target_file = resolved_rel
                    if not (root / resolved_rel).exists():
                        valid = False
                        reason = f"Target file does not exist: {resolved_rel}"
            if valid and anchor and target_file.lower().endswith(".md"):
                target_doc = parsed_cache.get(target_file) or _parse_file(root, target_file)
                slugs = {s["slug"].lower() for s in target_doc["sections"]} if target_doc else set()
                if anchor.lower() not in slugs:
                    valid = False
                    reason = f"Anchor #{anchor} not found in {target_file}."
            if not valid:
                broken_count += 1
            if not broken_only or not valid:
                resolved_display = f"{target_file}#{anchor}" if anchor else target_file
                results.append({
                    **link,
                    "file": rel,
                    "resolved_target": resolved_display,
                    "valid": valid,
                    "reason": reason,
                })

    return {
        "action": "links",
        "broken_only": broken_only,
        "broken_count": broken_count,
        "total": len(results),
        "links": results,
    }


def doc_references(workspace_root: Path, query: str, *, limit: int = 50) -> dict[str, Any]:
    if not isinstance(query, str) or not query.strip():
        raise ValueError("Docs references requires a non-empty semantic node ID or identifier.")
    trimmed = query.strip()
    refs = doc_references_for_targets(workspace_root, [trimmed], limit=limit)
    return {
        "action": "references",
        "query": trimmed,
        "total": len(refs),
        "references": refs,
    }


def replace_doc_section(
    workspace_root: Path,
    relative_path: str,
    heading: str,
    body: str,
    *,
    include_subsections: bool = False,
) -> dict[str, Any]:
    root = workspace_root.resolve()
    path_part, heading_part = _split_path_anchor(relative_path, heading)
    rel = _normalize_doc_path(root, path_part)
    parsed = _parse_file(root, rel)
    if parsed is None:
        raise ValueError(f"Markdown document not found or unreadable: {rel}")
    section = _resolve_section(parsed["sections"], heading_part, strict=True)
    if section is None:
        raise ValueError(f"Section {heading_part!r} not found in {rel}.")

    lines = list(parsed["lines"])
    start_idx = section["content_start_line"] - 1
    end_line = section["subtree_end_line"] if include_subsections else section["end_line"]
    replace_end_idx = max(start_idx, end_line)

    norm_body = body.replace("\r\n", "\n").strip("\r\n")
    replacement = [""] if not norm_body else ["", *norm_body.split("\n"), ""]
    if end_line >= len(lines) and replacement and replacement[-1] == "":
        replacement.pop()

    lines[start_idx:replace_end_idx] = replacement
    (root / rel).write_text("\n".join(lines) + "\n", encoding="utf-8")
    return {
        "action": "replace-section",
        "path": rel,
        "slug": section["slug"],
        "title": section["title"],
        "include_subsections": include_subsections,
    }


def insert_doc_section(
    workspace_root: Path,
    relative_path: str,
    heading: str,
    body: str,
    *,
    after_heading: str = "",
    level: int | None = None,
) -> dict[str, Any]:
    root = workspace_root.resolve()
    rel = _normalize_doc_path(root, relative_path)
    title = heading.strip()
    if not title:
        raise ValueError("insert_section requires a non-empty heading title.")
    parsed = _parse_file(root, rel)
    if parsed is None:
        raise ValueError(f"Markdown document not found or unreadable: {rel}")
    lines = list(parsed["lines"])
    insert_idx = len(lines)
    eff_level = level

    if after_heading.strip():
        anchor = _resolve_section(parsed["sections"], after_heading, strict=True)
        if anchor is None:
            raise ValueError(f"Anchor section {after_heading!r} not found in {rel}.")
        insert_idx = anchor["subtree_end_line"]
        if eff_level is None:
            eff_level = anchor["level"]
    elif eff_level is None:
        eff_level = 2
    if not isinstance(eff_level, int) or eff_level < 1 or eff_level > 6:
        raise ValueError("Markdown heading level must be between 1 and 6.")

    norm_body = body.replace("\r\n", "\n").strip("\r\n")
    block: list[str] = ["", f"{'#' * eff_level} {title}"]
    if norm_body:
        block.append("")
        block.extend(norm_body.split("\n"))
    if insert_idx < len(lines) and lines[insert_idx].strip():
        block.append("")
    starts_with_blank = True
    if insert_idx > 0 and not lines[insert_idx - 1].strip():
        block.pop(0)
        starts_with_blank = False
    inserted_heading_line = insert_idx + (2 if starts_with_blank else 1)

    lines[insert_idx:insert_idx] = block
    updated = "\n".join(lines) + "\n"
    (root / rel).write_text(updated, encoding="utf-8")

    reparsed = parse_markdown(rel, updated)
    assigned_slug = slugify(title)
    for sec in reparsed["sections"]:
        if sec["start_line"] == inserted_heading_line:
            assigned_slug = sec["slug"]
            break

    return {
        "action": "insert-section",
        "path": rel,
        "slug": assigned_slug,
        "heading": title,
        "level": eff_level,
    }
