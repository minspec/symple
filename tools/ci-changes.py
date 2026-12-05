#!/usr/bin/env python3
"""Classify changed repository paths for CI lane selection (fail-closed)."""

from __future__ import annotations

import argparse
from collections.abc import Iterable
import json
import os
from pathlib import Path
import re
import subprocess
import sys


ROOT = Path(__file__).resolve().parents[1]
COMMIT_SHA_RE = re.compile(r"^(?:[0-9a-fA-F]{40}|[0-9a-fA-F]{64})$")
SAFE_EVENT_RE = re.compile(r"^[A-Za-z0-9_.-]+$")

# Only repository-governance documents that are excluded from Composer archives and
# do not affect PHP/Python code, shipped docs, test fixtures, or CI wiring may skip
# the slower harness and archive-consumer lanes on pull requests. Every other path
# (including unknown or newly added paths) fails closed and runs all lanes.
REPO_DOCS_ONLY_PATHS: frozenset[str] = frozenset({
    "AGENTS.md",
    "CONTRIBUTING.md",
    "SECURITY.md",
    "CHANGELOG.md",
    "docs/repository-gates.md",
    "docs/AGENT-ONBOARDING.md",
    ".github/pull_request_template.md",
    ".github/CODEOWNERS",
})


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


def full_decision(reason: str) -> dict[str, object]:
    return {
        "lint": True,
        "test": True,
        "harness": True,
        "archive_consumer": True,
        "classification": "full",
        "reason": reason,
    }


def classify_paths(paths: Iterable[str] | None, *, event_name: str = "pull_request") -> dict[str, object]:
    """Select CI lanes from changed paths; unknown or missing inputs fail closed."""
    if event_name != "pull_request":
        label = event_name if SAFE_EVENT_RE.fullmatch(event_name) else "non-pull_request"
        return full_decision(f"full run for {label} event")

    if paths is None:
        return full_decision("fail-closed: changed paths unavailable")

    raw_paths = list(paths)
    if not raw_paths:
        return full_decision("fail-closed: empty changed-path list")

    for raw in raw_paths:
        normalized = normalize_path(raw)
        if normalized is None or normalized not in REPO_DOCS_ONLY_PATHS:
            return full_decision("code, package, config, or workflow paths changed")

    return {
        "lint": True,
        "test": True,
        "harness": False,
        "archive_consumer": False,
        "classification": "repo-docs-only",
        "reason": "only repository documentation paths changed",
    }


def resolve_commit(ref: str, *, repo: Path) -> str:
    if not ref or ref.startswith("-") or "\x00" in ref or "\r" in ref or "\n" in ref:
        raise ValueError(f"Invalid Git ref: {ref!r}")
    sha = subprocess.check_output(
        ["git", "rev-parse", "--verify", f"{ref}^{{commit}}"],
        cwd=repo,
        stderr=subprocess.PIPE,
        text=True,
    ).strip()
    if not COMMIT_SHA_RE.fullmatch(sha):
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
    for key in ("lint", "test", "harness", "archive_consumer", "classification", "reason"):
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
