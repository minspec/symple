"""Shared runtime helpers for the archive and consumer acceptance harness."""
from __future__ import annotations

from contextlib import contextmanager
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
DEV_DIR = ROOT / "dev"
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))

from conf_graph import load_config_graph, load_yaml  # noqa: E402

_GRAPH = load_config_graph(ROOT)
ARCHIVE_CONF = _GRAPH.data("conf.packaging.archive")
RUNTIME_CONF = _GRAPH.data("conf.harness.runtime")
TIMEOUTS = RUNTIME_CONF["timeouts"]
PATHS = RUNTIME_CONF["paths"]

PACKAGE_NAME = str(ARCHIVE_CONF["package_name"])
UPSTREAM = str(ARCHIVE_CONF["upstream"])
BROWSER_DIAGNOSTICS_MODULE = str(ARCHIVE_CONF["browser_diagnostics_module"])
CONSUMER_SKILL_NAMES = tuple(ARCHIVE_CONF["consumer_skills"])
LEGACY_MATE_PACKAGES = tuple(ARCHIVE_CONF["legacy_mate_packages"])
MATE_TOOLS = tuple(ARCHIVE_CONF["mate_tools"])
FIXTURE = ROOT / str(ARCHIVE_CONF["fixture"]["path"])
FIXTURE_PAGES = dict(ARCHIVE_CONF["fixture"]["pages"])
PANEL_PAGE = dict(ARCHIVE_CONF["fixture"]["panel_page"])
NON_FLEX_DEBUG_PACKAGES = set(ARCHIVE_CONF["fixture"]["non_flex_debug_packages"])
AUTO_SETUP_FILES = tuple(PATHS["auto_setup_files"])
SETUP_APPLY_FILES = tuple(PATHS["setup_apply_files"])
COMPOSER_OPTS = ["--prefer-dist", "--no-interaction", "--no-progress"]

_LOWER_HEX = frozenset("0123456789abcdef")


def is_lower_hex(value: object, length: int) -> bool:
    return isinstance(value, str) and len(value) == length and all(ch in _LOWER_HEX for ch in value)


def is_commit_sha(value: str) -> bool:
    return len(value) in (40, 64) and all(ch in _LOWER_HEX for ch in value)


def is_release_number(value: str) -> bool:
    parts = value.split(".")
    return len(parts) == 3 and all(p.isdigit() and (len(p) == 1 or not p.startswith("0")) for p in parts)


def is_iso_date(value: str) -> bool:
    parts = value.split("-")
    return len(parts) == 3 and len(parts[0]) == 4 and len(parts[1]) == 2 and len(parts[2]) == 2 and all(p.isdigit() for p in parts)


def pinned_native_versions(root: Path = ROOT) -> dict[str, str]:
    """Read exact native provider pins directly from composer.json (single source of truth)."""
    manifest = json.loads((root / "composer.json").read_text(encoding="utf-8"))
    require = manifest.get("require", {})
    return {name: str(require[name]) for name in ARCHIVE_CONF["native_providers"] if name in require}


@contextmanager
def operation(name: str):
    """Record a lifecycle telemetry event when SYMPLE_LIFECYCLE_EVENTS is active."""
    if not os.environ.get("SYMPLE_LIFECYCLE_EVENTS"):
        yield
        return
    from lifecycle_events import operation as record
    with record(name):
        yield


def is_php_script(path: Path) -> bool:
    try:
        with path.open("rb") as script:
            first_line = script.readline(256)
    except OSError:
        return False
    return first_line.startswith(b"#!") and b"php" in first_line


def php_bin() -> str:
    return os.environ.get("PHP_BIN", "php")


def composer_command() -> list[str]:
    executable = os.environ.get("COMPOSER_BIN", "composer")
    resolved = shutil.which(executable) or executable
    if executable.endswith(".phar") or is_php_script(Path(resolved)):
        return [php_bin(), resolved]
    return [executable]


def run_cmd(
    event: str,
    arguments: list[str],
    cwd: Path,
    *,
    timeout: float = float(TIMEOUTS["consumer_command_seconds"]),
    allowed: tuple[int, ...] = (0,),
    env: dict[str, str] | None = None,
) -> subprocess.CompletedProcess[str]:
    with operation(event):
        result = subprocess.run(arguments, cwd=cwd, text=True, capture_output=True, timeout=timeout, env=env)
        if result.returncode not in allowed:
            raise RuntimeError(
                f"Consumer command failed ({result.returncode}): {arguments[:5]!r}\n"
                + result.stderr[-4000:]
                + result.stdout[-4000:]
            )
        return result


def execute(name: str, arguments: list[str], application: Path, *, capture: bool = False) -> str:
    with operation(name):
        result = subprocess.run(
            arguments,
            cwd=application,
            check=True,
            text=True,
            stdout=subprocess.PIPE if capture else None,
        )
    return result.stdout if capture else ""


def symple_op(
    root: Path,
    php: str,
    name: str,
    *arguments: str,
    allowed: tuple[int, ...] = (0,),
    timeout: float = 120.0,
    bin_path: str = "vendor/bin/symple",
) -> dict:
    result = run_cmd(
        "symple." + name,
        [php, bin_path, name, "--project-root=.", "--format=json", *arguments],
        root,
        timeout=timeout,
        allowed=allowed,
    )
    document = json.loads(result.stdout)
    if document.get("operation") != name or document.get("status") == "failed":
        raise RuntimeError(f"Consumer {name} did not complete its public operation contract: {document}")
    return document


def operation_result(payload, operation_name: str):
    """Find the public operation envelope inside Mate's transport encoding."""
    if isinstance(payload, str):
        try:
            payload = json.loads(payload)
        except json.JSONDecodeError:
            return None
    if isinstance(payload, dict):
        if payload.get("operation") == operation_name:
            return payload
        children = payload.values()
    elif isinstance(payload, list):
        children = payload
    else:
        return None
    for child in children:
        result = operation_result(child, operation_name)
        if result is not None:
            return result
    return None


def snapshot(root: Path) -> dict[str, str]:
    result: dict[str, str] = {}
    for path in sorted(root.rglob("*")):
        relative = path.relative_to(root)
        if relative.parts[0] in {"vendor", "var"}:
            continue
        if path.is_symlink():
            result[relative.as_posix()] = "link:" + os.readlink(path)
        elif path.is_file():
            result[relative.as_posix()] = hashlib.sha256(path.read_bytes()).hexdigest()
    return result


def discard(*paths: Path) -> None:
    """Remove completed scenario directories between stages while retaining failures."""
    for path in paths:
        if path.is_dir() and not path.is_symlink():
            shutil.rmtree(path)
        elif path.exists() or path.is_symlink():
            path.unlink()


def instruction_sections(content: str, block: str = "AI_MATE_INSTRUCTIONS") -> tuple[str, str, str]:
    start = f"<!-- BEGIN {block} -->"
    end = f"<!-- END {block} -->"
    if content.count(start) != 1 or content.count(end) != 1:
        raise RuntimeError("Initialization must produce exactly one managed instruction block")
    before, rest = content.split(start, 1)
    managed, after = rest.split(end, 1)
    return before, managed, after


def consumer_instruction_parts(content: str, block: str = "AI_MATE_INSTRUCTIONS") -> tuple[str, str]:
    before, _, after = instruction_sections(content, block)
    return before, after


def extract_inline_code_spans(text: str) -> set[str]:
    spans: set[str] = set()
    for line in text.splitlines():
        idx = 0
        length = len(line)
        while idx < length:
            start = line.find("`", idx)
            if start == -1:
                break
            close = line.find("`", start + 1)
            if close == -1:
                break
            if close > start + 1:
                spans.add(line[start + 1:close])
            idx = close + 1
    return spans


def strip_atx_heading_prefix(text: str) -> str:
    cleaned: list[str] = []
    for line in text.splitlines():
        hashes = 0
        while hashes < len(line) and hashes < 6 and line[hashes] == "#":
            hashes += 1
        if 1 <= hashes <= 6 and hashes < len(line) and line[hashes] == " ":
            cleaned.append(line[hashes + 1:])
        else:
            cleaned.append(line)
    return "\n".join(cleaned)


def remove_dev_profiler_policy_yaml(framework_text: str) -> str:
    """Remove `when@dev.framework.profiler` via a real YAML parser (zero regex)."""
    doc = load_yaml(framework_text)
    if not isinstance(doc, dict):
        raise RuntimeError("Expected YAML mapping in config/packages/framework.yaml")
    when_dev = doc.get("when@dev")
    if not isinstance(when_dev, dict) or not isinstance(when_dev.get("framework"), dict) or "profiler" not in when_dev["framework"]:
        raise RuntimeError("Expected one dev profiler setting in the independent consumer fixture")
    del when_dev["framework"]["profiler"]
    if not when_dev["framework"]:
        del when_dev["framework"]
    if not when_dev:
        del doc["when@dev"]
    try:
        import yaml  # type: ignore[import-untyped]
        return yaml.safe_dump(doc, sort_keys=False)
    except ImportError:
        return json.dumps(doc, indent=2) + "\n"
