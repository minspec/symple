#!/usr/bin/env python3
"""Classify changed repository paths for CI lane selection (fail-closed, graph-configured)."""

from __future__ import annotations

import argparse
from collections.abc import Iterable
import json
import os
from pathlib import Path
import subprocess
import sys


ROOT = Path(__file__).resolve().parents[1]
if str(ROOT / "dev") not in sys.path:
    sys.path.insert(0, str(ROOT / "dev"))

from conf_graph import load_config_graph  # noqa: E402

_HEX_CHARS = frozenset("0123456789abcdefABCDEF")
_SAFE_EVENT_CHARS = frozenset("ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.-")


def _load_lanes_config(repo: Path = ROOT) -> dict[str, object]:
    return load_config_graph(repo).data("conf.ci.lanes")


_DEFAULT_LANES = _load_lanes_config(ROOT)
REPO_DOCS_ONLY_PATHS: frozenset[str] = frozenset(_DEFAULT_LANES["repo_docs_only_paths"])
PROVIDER_TRIGGER_PATHS: tuple[str, ...] = tuple(_DEFAULT_LANES["provider_trigger_paths"])


def is_commit_sha(value: str) -> bool:
    return len(value) in (40, 64) and all(ch in _HEX_CHARS for ch in value)


def is_safe_event_name(value: str) -> bool:
    return bool(value) and all(ch in _SAFE_EVENT_CHARS for ch in value)


def normalize_path(raw: str) -> str | None:
    """Normalize a repository-relative POSIX path, or return None if unsafe."""
    if not raw or "\x00" in raw or "\r" in raw or "\n" in raw or "\\" in raw:
        return None
    path = raw
    while path.startswith("./"):
        path = path[2:]
    if not path or path.startswith("/"):
        return None
    parts = path.split("/")
    if any(part in ("", ".", "..") for part in parts):
        return None
    return "/".join(parts)


def matches_path_rule(path: str, rule: str) -> bool:
    """Deterministic zero-regex matcher supporting exact paths and `dir/**` prefixes."""
    if rule.endswith("/**"):
        prefix = rule[:-3].rstrip("/")
        return path == prefix or path.startswith(prefix + "/")
    return path == rule


def matching_provider_rules(paths: Iterable[str], rules: Iterable[str] = PROVIDER_TRIGGER_PATHS) -> list[str]:
    matched: list[str] = []
    seen: set[str] = set()
    rule_list = list(rules)
    for raw in paths:
        normalized = normalize_path(raw)
        if normalized is None:
            continue
        for rule in rule_list:
            if rule not in seen and matches_path_rule(normalized, rule):
                seen.add(rule)
                matched.append(rule)
    return matched


def full_decision(
    reason: str,
    *,
    providers: bool = True,
    providers_reason: str | None = None,
) -> dict[str, object]:
    return {
        "lint": True,
        "test": True,
        "harness": True,
        "archive_consumer": True,
        "providers": providers,
        "classification": "full",
        "reason": reason,
        "providers_reason": providers_reason or reason,
    }


def classify_paths(
    paths: Iterable[str] | None,
    *,
    event_name: str = "pull_request",
    repo: Path = ROOT,
) -> dict[str, object]:
    """Select CI lanes from changed paths; unknown or missing inputs fail closed."""
    lanes_cfg = _DEFAULT_LANES if repo.resolve() == ROOT.resolve() else _load_lanes_config(repo)
    repo_docs_only = frozenset(lanes_cfg["repo_docs_only_paths"])
    provider_rules = tuple(lanes_cfg["provider_trigger_paths"])

    if event_name != "pull_request":
        label = event_name if is_safe_event_name(event_name) else "non-pull_request"
        return full_decision(
            f"full run for {label} event",
            providers=True,
            providers_reason=f"full provider run for {label} event",
        )

    if paths is None:
        return full_decision(
            "fail-closed: changed paths unavailable",
            providers=True,
            providers_reason="fail-closed: changed paths unavailable",
        )

    raw_paths = list(paths)
    if not raw_paths:
        return full_decision(
            "fail-closed: empty changed-path list",
            providers=True,
            providers_reason="fail-closed: empty changed-path list",
        )

    normalized_paths: list[str] = []
    all_docs_only = True
    unsafe_present = False
    for raw in raw_paths:
        normalized = normalize_path(raw)
        if normalized is None:
            unsafe_present = True
            all_docs_only = False
            continue
        normalized_paths.append(normalized)
        if normalized not in repo_docs_only:
            all_docs_only = False

    if all_docs_only:
        return {
            "lint": True,
            "test": True,
            "harness": False,
            "archive_consumer": False,
            "providers": False,
            "classification": "repo-docs-only",
            "reason": "only repository documentation paths changed",
            "providers_reason": "no provider-impacting paths changed",
        }

    if unsafe_present:
        return full_decision(
            "code, package, config, or workflow paths changed",
            providers=True,
            providers_reason="fail-closed: unsafe changed path encountered",
        )

    matched = matching_provider_rules(normalized_paths, provider_rules)
    if matched:
        return full_decision(
            "code, package, config, or workflow paths changed",
            providers=True,
            providers_reason="matched provider rules: " + ", ".join(matched),
        )
    return full_decision(
        "code, package, config, or workflow paths changed",
        providers=False,
        providers_reason="no provider-impacting paths changed",
    )


def resolve_commit(ref: str, *, repo: Path) -> str:
    if not ref or ref.startswith("-") or "\x00" in ref or "\r" in ref or "\n" in ref:
        raise ValueError(f"Invalid Git ref: {ref!r}")
    sha = subprocess.check_output(
        ["git", "rev-parse", "--verify", f"{ref}^{{commit}}"],
        cwd=repo,
        stderr=subprocess.PIPE,
        text=True,
    ).strip()
    if not is_commit_sha(sha):
        raise ValueError(f"Unexpected commit hash from git rev-parse: {sha!r}")
    return sha


def git_changed_paths(base: str, head: str, *, repo: Path = ROOT) -> list[str]:
    base_sha = resolve_commit(base, repo=repo)
    head_sha = resolve_commit(head, repo=repo)
    raw = subprocess.check_output(
        ["git", "diff", "--name-only", "--no-renames", "-z", f"{base_sha}...{head_sha}", "--"],
        cwd=repo,
        stderr=subprocess.PIPE,
    )
    return [os.fsdecode(part) for part in raw.split(b"\x00") if part]


def classify_git(
    event_name: str,
    base: str | None,
    head: str | None,
    *,
    repo: Path = ROOT,
) -> dict[str, object]:
    if event_name != "pull_request":
        return classify_paths(None, event_name=event_name)
    if not base or not head:
        return full_decision("fail-closed: missing pull request base or head SHA")
    try:
        paths = git_changed_paths(base, head, repo=repo)
    except (OSError, ValueError, subprocess.CalledProcessError) as error:
        print(f"ci-changes: failing closed because Git diff could not be read: {error}", file=sys.stderr)
        return full_decision("fail-closed: unable to determine changed paths")
    return classify_paths(paths, event_name=event_name)


def format_github_outputs(decision: dict[str, object]) -> str:
    lines: list[str] = []
    for key in (
        "lint",
        "test",
        "harness",
        "archive_consumer",
        "providers",
        "classification",
        "reason",
        "providers_reason",
    ):
        value = decision[key]
        if isinstance(value, bool):
            formatted = "true" if value else "false"
        else:
            formatted = str(value).replace("\r", " ").replace("\n", " ")
        lines.append(f"{key}={formatted}")
    return "\n".join(lines) + "\n"


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--event",
        default=os.environ.get("GITHUB_EVENT_NAME", ""),
        help="GitHub Actions event name (e.g., pull_request, push, workflow_dispatch, schedule)",
    )
    parser.add_argument("--base", default="", help="Base commit or ref for pull_request diffs")
    parser.add_argument("--head", default="", help="Head commit or ref for pull_request diffs")
    parser.add_argument("--repo", type=Path, default=ROOT, help="Git repository root")
    parser.add_argument("--paths", nargs="*", default=None, help="Explicit changed paths (skips Git diff)")
    parser.add_argument("--github-output", type=Path, default=None, help="Append step outputs to this file")
    args = parser.parse_args(argv)

    if args.paths is not None:
        decision = classify_paths(args.paths, event_name=args.event)
    else:
        decision = classify_git(args.event, args.base, args.head, repo=args.repo)

    if args.github_output is not None:
        with args.github_output.open("a", encoding="utf-8") as output:
            output.write(format_github_outputs(decision))

    print(json.dumps(decision, sort_keys=True))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
