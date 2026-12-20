#!/usr/bin/env python3
"""Verify or synchronize all repository dependency pins from dev/conf/deps/pins.yml (zero regex)."""
from __future__ import annotations

import argparse
import json
from pathlib import Path
import sys
from typing import Any


ROOT = Path(__file__).resolve().parents[1]
if str(ROOT / "dev") not in sys.path:
    sys.path.insert(0, str(ROOT / "dev"))

from conf_graph import load_config_graph, load_yaml_file  # noqa: E402


def _format_image_ref(spec: dict[str, Any]) -> str:
    return f"{spec['repository']}:{spec['tag']}@{spec['digest']}"


def _sync_composer_json(repo: Path, pins: dict[str, str], apply: bool) -> list[str]:
    path = repo / "composer.json"
    raw = path.read_text(encoding="utf-8")
    doc = json.loads(raw)
    require = doc.get("require", {})
    drifts: list[str] = []
    updated = raw
    for pkg, expected in pins.items():
        actual = require.get(pkg)
        if actual != expected:
            drifts.append(f"composer.json: require.{pkg} is {actual!r}, expected {expected!r}")
            if apply and isinstance(actual, str):
                old_line = f'"{pkg}": "{actual}"'
                new_line = f'"{pkg}": "{expected}"'
                if old_line in updated:
                    updated = updated.replace(old_line, new_line, 1)
    if apply and updated != raw:
        path.write_text(updated, encoding="utf-8")
    return drifts


def _sync_preparation_snapshot(repo: Path, pins: dict[str, str], apply: bool) -> list[str]:
    path = repo / "src/Preparation/PreparationSnapshot.php"
    lines = path.read_text(encoding="utf-8").splitlines(keepends=True)
    drifts: list[str] = []
    in_req = False
    found: dict[str, str] = {}
    new_lines: list[str] = []

    for line in lines:
        stripped = line.strip()
        if "public const REQUIREMENTS" in stripped:
            in_req = True
            new_lines.append(line)
            continue
        if in_req and stripped.startswith("];"):
            in_req = False
            new_lines.append(line)
            continue
        if in_req and "=>" in stripped:
            left, _, right = stripped.partition("=>")
            pkg = left.strip().strip("'\"")
            val = right.strip().rstrip(",").strip("'\"")
            if pkg in pins:
                found[pkg] = val
                expected = pins[pkg]
                if val != expected:
                    drifts.append(f"src/Preparation/PreparationSnapshot.php: REQUIREMENTS[{pkg!r}] is {val!r}, expected {expected!r}")
                    if apply:
                        line = line.replace(f"'{val}'", f"'{expected}'", 1)
        new_lines.append(line)

    for pkg, expected in pins.items():
        if pkg not in found:
            drifts.append(f"src/Preparation/PreparationSnapshot.php: missing REQUIREMENTS[{pkg!r}] (expected {expected!r})")

    if apply and new_lines != lines:
        path.write_text("".join(new_lines), encoding="utf-8")
    return drifts


def _sync_provider_tags(repo: Path, provider_cfg: dict[str, Any], apply: bool) -> list[str]:
    rel = str(provider_cfg["file"])
    path = repo / rel
    lines = path.read_text(encoding="utf-8").splitlines(keepends=True)
    drifts: list[str] = []
    expected_vars = {
        str(entry["variable"]): str(entry["tag"])
        for key, entry in provider_cfg.items()
        if key != "file" and isinstance(entry, dict)
    }
    found: set[str] = set()
    new_lines: list[str] = []

    for line in lines:
        updated_line = line
        for var_name, expected_tag in expected_vars.items():
            prefix = f"{var_name}=${{SYMPLE_MAGO_IMAGE:-"
            if line.startswith(prefix) and line.rstrip("\r\n").endswith("}"):
                found.add(var_name)
                actual_tag = line.rstrip("\r\n")[len(prefix):-1]
                if actual_tag != expected_tag:
                    drifts.append(f"{rel}: {var_name} defaults to {actual_tag!r}, expected {expected_tag!r}")
                    if apply:
                        ending = "\r\n" if line.endswith("\r\n") else ("\n" if line.endswith("\n") else "")
                        updated_line = f"{prefix}{expected_tag}}}{ending}"
        new_lines.append(updated_line)

    for var_name, expected_tag in expected_vars.items():
        if var_name not in found:
            drifts.append(f"{rel}: missing variable assignment for {var_name} (expected {expected_tag!r})")

    if apply and new_lines != lines:
        path.write_text("".join(new_lines), encoding="utf-8")
    return drifts


def _sync_docker_images(repo: Path, docker_images: dict[str, Any], apply: bool) -> list[str]:
    drifts: list[str] = []
    by_file: dict[str, list[tuple[str, dict[str, Any], dict[str, Any]]]] = {}
    for image_key, spec in docker_images.items():
        for target in spec.get("targets", []):
            by_file.setdefault(str(target["file"]), []).append((image_key, spec, target))

    for rel, entries in sorted(by_file.items()):
        path = repo / rel
        lines = path.read_text(encoding="utf-8").splitlines(keepends=True)
        new_lines = list(lines)
        for image_key, spec, target in entries:
            expected_ref = _format_image_ref(spec)
            kind = str(target["kind"])
            matched = False
            for idx, line in enumerate(new_lines):
                stripped = line.strip()
                ending = "\r\n" if line.endswith("\r\n") else ("\n" if line.endswith("\n") else "")
                if kind == "arg":
                    arg_prefix = f"ARG {target['name']}="
                    if stripped.startswith(arg_prefix):
                        matched = True
                        actual_ref = stripped[len(arg_prefix):]
                        if actual_ref != expected_ref:
                            drifts.append(f"{rel}: {arg_prefix}{actual_ref} != expected {expected_ref}")
                            if apply:
                                indent = line[:len(line) - len(line.lstrip(" "))]
                                new_lines[idx] = f"{indent}{arg_prefix}{expected_ref}{ending}"
                        break
                elif kind == "from":
                    if not stripped.upper().startswith("FROM "):
                        continue
                    parts = stripped.split()
                    if len(parts) < 2:
                        continue
                    img_token = parts[1]
                    stage = target.get("stage")
                    has_stage = len(parts) >= 4 and parts[2].upper() == "AS"
                    actual_stage = parts[3] if has_stage else None
                    repo_prefix = f"{spec['repository']}:"
                    if stage is not None:
                        if actual_stage != stage:
                            continue
                    elif has_stage or not img_token.startswith(repo_prefix):
                        continue
                    matched = True
                    if img_token != expected_ref:
                        drifts.append(f"{rel}: FROM {img_token} != expected {expected_ref}")
                        if apply:
                            parts[1] = expected_ref
                            indent = line[:len(line) - len(line.lstrip(" "))]
                            new_lines[idx] = indent + " ".join(parts) + ending
                    break
            if not matched:
                drifts.append(f"{rel}: could not locate Dockerfile target for {image_key} ({target!r})")
        if apply and new_lines != lines:
            path.write_text("".join(new_lines), encoding="utf-8")
    return drifts


def _sync_npm_pins(repo: Path, npm_pins: list[dict[str, Any]], apply: bool) -> list[str]:
    drifts: list[str] = []
    for entry in npm_pins:
        rel = str(entry["file"])
        section = str(entry["section"])
        pkg = str(entry["package"])
        expected = str(entry["version"])
        path = repo / rel
        raw = path.read_text(encoding="utf-8")
        doc = json.loads(raw)
        actual = doc.get(section, {}).get(pkg)
        if actual != expected:
            drifts.append(f"{rel}: {section}.{pkg} is {actual!r}, expected {expected!r}")
            if apply and isinstance(actual, str):
                updated = raw.replace(f'"{pkg}": "{actual}"', f'"{pkg}": "{expected}"', 1)
                path.write_text(updated, encoding="utf-8")
    return drifts


def _sync_tool_versions(repo: Path, tool_versions: dict[str, Any], apply: bool) -> list[str]:
    drifts: list[str] = []

    # 1. uv version across workflow setup-uv steps.
    uv_cfg = tool_versions.get("uv", {})
    uv_expected = str(uv_cfg.get("version", ""))
    for rel in uv_cfg.get("workflow_files", []):
        path = repo / rel
        lines = path.read_text(encoding="utf-8").splitlines(keepends=True)
        new_lines = list(lines)
        in_setup_uv = False
        matched = False
        for idx, line in enumerate(new_lines):
            stripped = line.strip()
            if "uses:" in stripped and "astral-sh/setup-uv@" in stripped:
                in_setup_uv = True
                continue
            if in_setup_uv and stripped.startswith("version:"):
                matched = True
                _, _, raw_val = stripped.partition(":")
                actual = raw_val.strip().strip("'\"")
                if actual != uv_expected:
                    drifts.append(f"{rel}: setup-uv version is {actual!r}, expected {uv_expected!r}")
                    if apply:
                        new_lines[idx] = line.replace(actual, uv_expected, 1)
                in_setup_uv = False
            elif in_setup_uv and stripped.startswith("- "):
                in_setup_uv = False
        if not matched:
            drifts.append(f"{rel}: missing astral-sh/setup-uv version setting")
        if apply and new_lines != lines:
            path.write_text("".join(new_lines), encoding="utf-8")

    # 2. symfony-lsp ARG in Serena Dockerfile.
    sf_cfg = tool_versions.get("symfony_lsp", {})
    if sf_cfg:
        rel = str(sf_cfg["dockerfile"])
        arg_name = str(sf_cfg["arg"])
        expected = str(sf_cfg["version"])
        path = repo / rel
        lines = path.read_text(encoding="utf-8").splitlines(keepends=True)
        new_lines = list(lines)
        prefix = f"ARG {arg_name}="
        matched = False
        for idx, line in enumerate(new_lines):
            stripped = line.strip()
            if stripped.startswith(prefix):
                matched = True
                actual = stripped[len(prefix):]
                if actual != expected:
                    drifts.append(f"{rel}: {prefix}{actual} != expected {expected}")
                    if apply:
                        ending = "\r\n" if line.endswith("\r\n") else ("\n" if line.endswith("\n") else "")
                        new_lines[idx] = f"{prefix}{expected}{ending}"
                break
        if not matched:
            drifts.append(f"{rel}: missing {prefix}")
        if apply and new_lines != lines:
            path.write_text("".join(new_lines), encoding="utf-8")

    # 3. actionlint and shellcheck env pins in ci.yml.
    for tool_name, ver_env, sha_env in (
        ("actionlint", "ACTIONLINT_VERSION", "ACTIONLINT_SHA256"),
        ("shellcheck", "SHELLCHECK_VERSION", "SHELLCHECK_SHA256"),
    ):
        cfg = tool_versions.get(tool_name)
        if not cfg:
            continue
        rel = str(cfg["workflow"])
        path = repo / rel
        lines = path.read_text(encoding="utf-8").splitlines(keepends=True)
        new_lines = list(lines)
        for env_key, expected in ((ver_env, str(cfg["version"])), (sha_env, str(cfg["sha256"]))):
            matched = False
            for idx, line in enumerate(new_lines):
                stripped = line.strip()
                if stripped.startswith(f"{env_key}:"):
                    matched = True
                    _, _, raw_val = stripped.partition(":")
                    actual = raw_val.strip().strip("'\"")
                    if actual != expected:
                        drifts.append(f"{rel}: {env_key} is {actual!r}, expected {expected!r}")
                        if apply:
                            new_lines[idx] = line.replace(actual, expected, 1)
                    break
            if not matched:
                drifts.append(f"{rel}: missing env pin {env_key}")
        if apply and new_lines != lines:
            path.write_text("".join(new_lines), encoding="utf-8")

    return drifts


def _action_base_name(uses_target: str) -> str:
    """Normalize `owner/repo/subpath` -> `owner/repo` for multi-action repos like codeql-action."""
    parts = uses_target.split("/")
    return "/".join(parts[:2]) if len(parts) >= 2 else uses_target


def _sync_github_actions(repo: Path, actions_cfg: dict[str, Any], apply: bool) -> list[str]:
    drifts: list[str] = []
    workflows_dir = repo / ".github/workflows"
    if not workflows_dir.is_dir():
        return drifts

    for wf in sorted(workflows_dir.glob("*.yml")):
        rel = wf.relative_to(repo).as_posix()
        # Validate workflow parses cleanly via our zero-regex YAML loader.
        load_yaml_file(wf)
        lines = wf.read_text(encoding="utf-8").splitlines(keepends=True)
        new_lines = list(lines)

        for idx, line in enumerate(new_lines):
            stripped = line.strip()
            if stripped.startswith("- uses:"):
                rhs = stripped[len("- uses:"):].strip()
            elif stripped.startswith("uses:"):
                rhs = stripped[len("uses:"):].strip()
            else:
                continue
            if rhs.startswith("./") or "@" not in rhs:
                continue
            spec_part, _, comment_part = rhs.partition("#")
            action_ref = spec_part.strip()
            target_path, _, actual_sha = action_ref.partition("@")
            base_action = _action_base_name(target_path)
            if base_action not in actions_cfg:
                drifts.append(f"{rel}:{idx + 1}: uncataloged GitHub Action {base_action!r} (add to dev/conf/deps/pins.yml)")
                continue
            cfg = actions_cfg[base_action]
            expected_sha = str(cfg["sha"])
            expected_comment = str(cfg.get("comment") or cfg["version"])
            actual_comment = comment_part.strip()
            if actual_sha != expected_sha or (actual_comment and actual_comment != expected_comment):
                drifts.append(
                    f"{rel}:{idx + 1}: {target_path}@{actual_sha} (# {actual_comment}) "
                    f"!= expected @{expected_sha} (# {expected_comment})"
                )
                if apply:
                    ending = "\r\n" if line.endswith("\r\n") else ("\n" if line.endswith("\n") else "")
                    uses_pos = line.index("uses:")
                    prefix = line[:uses_pos + len("uses:")]
                    new_lines[idx] = f"{prefix} {target_path}@{expected_sha} # {expected_comment}{ending}"

        if apply and new_lines != lines:
            wf.write_text("".join(new_lines), encoding="utf-8")

    return drifts


def run_sync(repo: Path, *, apply: bool = False) -> list[str]:
    pins_data = load_config_graph(repo).data("conf.deps.pins")
    drifts: list[str] = []
    drifts.extend(_sync_composer_json(repo, dict(pins_data["composer_exact_pins"]), apply))
    drifts.extend(_sync_preparation_snapshot(repo, dict(pins_data["composer_exact_pins"]), apply))
    drifts.extend(_sync_provider_tags(repo, dict(pins_data["provider_images"]), apply))
    drifts.extend(_sync_docker_images(repo, dict(pins_data["docker_images"]), apply))
    drifts.extend(_sync_npm_pins(repo, list(pins_data["npm_exact_pins"]), apply))
    drifts.extend(_sync_tool_versions(repo, dict(pins_data["tool_versions"]), apply))
    drifts.extend(_sync_github_actions(repo, dict(pins_data["github_actions"]), apply))
    return drifts


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", type=Path, default=ROOT, help="Repository root")
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--check", action="store_true", help="Verify all pinned files match dev/conf/deps/pins.yml")
    mode.add_argument("--apply", action="store_true", help="Synchronize all pinned files from dev/conf/deps/pins.yml")
    args = parser.parse_args(argv)

    repo = args.repo.resolve()
    drifts = run_sync(repo, apply=args.apply)
    if args.apply:
        if drifts:
            print(f"Synchronized {len(drifts)} pin reference(s) from dev/conf/deps/pins.yml:")
            for item in drifts:
                print(f"  - {item}")
        else:
            print("All dependency pins already match dev/conf/deps/pins.yml.")
        remaining = run_sync(repo, apply=False)
        if remaining:
            for item in remaining:
                print(f"ERROR (unreconciled): {item}", file=sys.stderr)
            return 1
        return 0

    if drifts:
        print(f"Found {len(drifts)} dependency pin drift(s) against dev/conf/deps/pins.yml:", file=sys.stderr)
        for item in drifts:
            print(f"  - {item}", file=sys.stderr)
        return 1

    print("OK: all Composer, npm, Docker, tool, and GitHub Action pins match dev/conf/deps/pins.yml.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
