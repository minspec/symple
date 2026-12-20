#!/usr/bin/env python3
"""Verify the exported Composer archive of minspec/symple and its independent consumer lifecycle.

Composer installs `git archive HEAD` from the repository root (committed files only). This script checks that
archive against an explicit allowlist and denylist independent of `.gitattributes`, and optionally installs the
exported archive into independent Symfony consumers (`--consumer`, `--providers`).
"""

from __future__ import annotations

import argparse
import copy
from contextlib import contextmanager
import fnmatch
import hashlib
import io
import json
import os
from pathlib import Path, PurePosixPath
import posixpath
import secrets
import shutil
import subprocess
import sys
import tarfile
import tempfile
from urllib.parse import unquote, urlsplit


ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "dev"))

from conf_graph import load_config_graph  # noqa: E402

_ARCHIVE_CONF = load_config_graph(ROOT).data("conf.packaging.archive")
_FIXTURE_CONF = _ARCHIVE_CONF["fixture"]

PACKAGE_NAME = str(_ARCHIVE_CONF["package_name"])
BROWSER_DIAGNOSTICS_MODULE = str(_ARCHIVE_CONF["browser_diagnostics_module"])
CONSUMER_SKILL_NAMES = tuple(_ARCHIVE_CONF["consumer_skills"])
FIXTURE = ROOT / str(_FIXTURE_CONF["path"])
FIXTURE_PAGES = dict(_FIXTURE_CONF["pages"])
PANEL_PAGE = dict(_FIXTURE_CONF["panel_page"])
LEGACY_MATE_PACKAGES = tuple(_ARCHIVE_CONF["legacy_mate_packages"])
UPSTREAM = str(_ARCHIVE_CONF["upstream"])

# Development-only content: no exported path may be inside these directories or be one of these files.
DEVELOPMENT_DIRECTORIES = tuple(_ARCHIVE_CONF["development_directories"])
DEVELOPMENT_FILES = set(_ARCHIVE_CONF["development_files"])
# Every file the source tree holds under these package directories must be exported.
PACKAGE_DIRECTORIES = tuple(_ARCHIVE_CONF["package_directories"])
ENTRY_DOCUMENTS = tuple(_ARCHIVE_CONF["entry_documents"])
REQUIRED_FILES = tuple(_ARCHIVE_CONF["required_files"])
ALLOWED_ROOT_FILES = set(_ARCHIVE_CONF["allowed_root_files"])
PACKAGE_INSTRUCTIONS_HEADING = str(_ARCHIVE_CONF["package_instructions_heading"])
MATE_TOOLS = tuple(_ARCHIVE_CONF["mate_tools"])
_LOWER_HEX = frozenset("0123456789abcdef")


def _is_commit_sha(value: str) -> bool:
    return len(value) in (40, 64) and all(ch in _LOWER_HEX for ch in value)


def _is_release_number(value: str) -> bool:
    parts = value.split(".")
    if len(parts) != 3:
        return False
    for part in parts:
        if not part.isdigit():
            return False
        if len(part) > 1 and part.startswith("0"):
            return False
    return True


def _is_iso_date(value: str) -> bool:
    parts = value.split("-")
    return len(parts) == 3 and len(parts[0]) == 4 and len(parts[1]) == 2 and len(parts[2]) == 2 and all(p.isdigit() for p in parts)


def _strip_inline_code_spans(line: str) -> str:
    out: list[str] = []
    idx = 0
    length = len(line)
    while idx < length:
        if line[idx] == "`":
            end_ticks = idx
            while end_ticks < length and line[end_ticks] == "`":
                end_ticks += 1
            ticks = line[idx:end_ticks]
            close = line.find(ticks, end_ticks)
            if close != -1:
                idx = close + len(ticks)
                continue
        out.append(line[idx])
        idx += 1
    return "".join(out)


def _extract_inline_code_spans(text: str) -> set[str]:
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


def _strip_atx_heading_prefix(text: str) -> str:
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


@contextmanager
def operation(name: str):
    """Load the live journal only when requested so archive verification also works standalone."""
    if not os.environ.get("SYMPLE_LIFECYCLE_EVENTS"):
        yield
        return
    from lifecycle_events import operation as record
    with record(name):
        yield


def composer_command() -> list[str]:
    """Run Composer; a PHAR or a PHP script (Composer's usual install) runs with PHP_BIN when it is set."""
    executable = os.environ.get("COMPOSER_BIN", "composer")
    resolved = shutil.which(executable) or executable
    if executable.endswith(".phar") or is_php_script(Path(resolved)):
        return [os.environ.get("PHP_BIN", "php"), resolved]
    return [executable]


def is_php_script(path: Path) -> bool:
    try:
        with path.open("rb") as script:
            first_line = script.readline(256)
    except OSError:
        return False
    return first_line.startswith(b"#!") and b"php" in first_line


def development_only(path: str) -> bool:
    if path in DEVELOPMENT_FILES:
        return True
    return any(path == directory or path.startswith(directory + "/") for directory in DEVELOPMENT_DIRECTORIES)


def source_files(revision: str) -> list[str]:
    """The committed source files corresponding to this archive."""
    listed = subprocess.check_output(["git", "ls-tree", "-r", "-z", "--name-only", revision], cwd=ROOT)
    return [os.fsdecode(path) for path in listed.split(b"\0") if path]


def as_list(value) -> list[str]:
    if value is None:
        return []
    return [value] if isinstance(value, str) else list(value)


def _fence_marker(line: str) -> tuple[str, str] | None:
    stripped = line.lstrip(" ")
    if len(line) - len(stripped) > 3:
        return None
    if stripped.startswith("```") or stripped.startswith("~~~"):
        ch = stripped[0]
        count = 0
        while count < len(stripped) and stripped[count] == ch:
            count += 1
        return stripped[:count], stripped[count:]
    return None


def _read_link_destination(text: str, pos: int) -> tuple[str | None, int]:
    length = len(text)
    while pos < length and text[pos] in (" ", "\t"):
        pos += 1
    if pos >= length:
        return None, pos
    if text[pos] == "<":
        close = text.find(">", pos + 1)
        if close == -1:
            return None, length
        return text[pos + 1:close], close + 1
    start = pos
    while pos < length and not text[pos].isspace() and text[pos] != ")":
        pos += 1
    return (text[start:pos] if pos > start else None), pos


def entry_document_links(markdown: str):
    """Relative file links from inline Markdown and reference definitions in the visitor guides."""
    fence = ""
    for line in markdown.splitlines():
        marker = _fence_marker(line)
        if marker is not None:
            run, tail = marker
            if not fence:
                fence = run
            elif run.startswith(fence) and not tail.strip():
                fence = ""
            continue
        if fence or line.startswith(("    ", "\t")):
            continue
        prose = _strip_inline_code_spans(line)
        stripped = prose.lstrip(" ")
        if len(prose) - len(stripped) <= 3 and stripped.startswith("["):
            close_ref = stripped.find("]:")
            if close_ref > 1:
                dest, _ = _read_link_destination(stripped, close_ref + 2)
                if dest:
                    target = urlsplit(dest)
                    if target.path and not (target.scheme or target.netloc or target.path.startswith("/")):
                        yield unquote(target.path)
                continue
        pos = 0
        while True:
            idx = prose.find("](", pos)
            if idx == -1:
                break
            dest, pos = _read_link_destination(prose, idx + 2)
            if dest:
                target = urlsplit(dest)
                if target.path and not (target.scheme or target.netloc or target.path.startswith("/")):
                    yield unquote(target.path)


@operation("archive.verify")
def check_archive(archive: Path, revision: str) -> int:
    with tarfile.open(archive, mode="r:") as package:
        paths: dict[str, tarfile.TarInfo] = {}
        for member in package.getmembers():
            path = PurePosixPath(member.name)
            if path.is_absolute() or ".." in path.parts:
                raise RuntimeError(f"Unsafe archive path: {member.name}")
            normalized = path.as_posix().removeprefix("./")
            if normalized == ".":
                continue
            if member.issym() or member.islnk():
                raise RuntimeError(f"Package must contain portable regular files: {normalized}")
            if not (member.isfile() or member.isdir()):
                raise RuntimeError(f"Package must contain only regular files and directories: {normalized}")
            if development_only(normalized):
                raise RuntimeError(f"Development-only content exported: {normalized}")
            paths[normalized] = member

        for name, entry in paths.items():
            if not entry.isfile():
                continue
            parts = PurePosixPath(name).parts
            if name in ALLOWED_ROOT_FILES:
                continue
            if len(parts) > 1 and parts[0] in PACKAGE_DIRECTORIES:
                continue
            raise RuntimeError(f"Unexpected file exported in package archive: {name}")

        def exported_file(name: str) -> bool:
            return name in paths and paths[name].isfile()

        def exported_directory(name: str) -> bool:
            prefix = name.rstrip("/") + "/"
            return any(path.startswith(prefix) and entry.isfile() for path, entry in paths.items())

        tracked = source_files(revision)
        package_prefixes = tuple(f"{directory}/" for directory in PACKAGE_DIRECTORIES)
        package_files = [name for name in tracked if name.startswith(package_prefixes)]
        for required in (*REQUIRED_FILES, *package_files):
            if not exported_file(required):
                raise RuntimeError(f"Required file missing from the archive: {required}")

        # Entry guides must not have broken relative links inside the distributed archive.
        for document in ENTRY_DOCUMENTS:
            content = package.extractfile(paths[document])
            for target in entry_document_links(content.read().decode("utf-8")):
                resolved = posixpath.normpath(posixpath.join(posixpath.dirname(document), target))
                if resolved != "." and resolved not in paths:
                    raise RuntimeError(f"Broken relative link in archived {document}: {target} resolves to {resolved}")

        instructions = package.extractfile(paths["INSTRUCTIONS.md"])
        if instructions is None or PACKAGE_INSTRUCTIONS_HEADING not in instructions.read().decode("utf-8"):
            raise RuntimeError("The archive lacks the instructions heading that identifies Mate's installed guidance")

        manifest_file = package.extractfile(paths["composer.json"])
        if manifest_file is None:
            raise RuntimeError("Cannot read exported Composer metadata")
        manifest = json.load(manifest_file)
        if manifest.get("name") != PACKAGE_NAME:
            raise RuntimeError(f"Unexpected Composer package identity: {manifest.get('name')!r}")
        executables = as_list(manifest.get("bin"))
        if not executables:
            raise RuntimeError("The Composer package declares no executable")
        for executable in executables:
            if not exported_file(executable):
                raise RuntimeError(f"Declared Composer executable missing from the archive: {executable}")
            if not paths[executable].mode & 0o111:
                raise RuntimeError(f"Declared Composer executable is not executable in the archive: {executable}")
        namespaces = manifest.get("autoload", {}).get("psr-4", {})
        if not namespaces:
            raise RuntimeError("The Composer package declares no PSR-4 autoloading")
        for namespace_path in namespaces.values():
            for path in as_list(namespace_path):
                if not exported_directory(path):
                    raise RuntimeError(f"Autoload directory missing from the archive: {path}")
        mate = manifest.get("extra", {}).get("ai-mate")
        if not isinstance(mate, dict):
            raise RuntimeError("The Composer package declares no Mate extension (extra.ai-mate)")
        for key in ("scan-dirs", "includes", "instructions", "skills"):
            declared = as_list(mate.get(key))
            if not declared:
                raise RuntimeError(f"The Mate extension declares no {key}")
            for path in declared:
                if not (exported_file(path) or exported_directory(path)):
                    raise RuntimeError(f"Mate extension path ({key}) missing from the archive: {path}")

    return sum(entry.isfile() for entry in paths.values())


def execute(name: str, arguments: list[str], application: Path, *, capture: bool = False) -> str:
    with operation(name):
        result = subprocess.run(arguments, cwd=application, check=True, text=True,
                                stdout=subprocess.PIPE if capture else None)
    return result.stdout if capture else ""


def check_mate_versions(application: Path, *, baseline: bool = False) -> None:
    installed = json.loads((application / "vendor/composer/installed.json").read_text())["packages"]
    versions = {p["name"]: p["version"].removeprefix("v") for p in installed}
    expected = LEGACY_MATE_PACKAGES if baseline else (*LEGACY_MATE_PACKAGES, "symfony/ai-monolog-mate-extension")
    for name in expected:
        version = versions.get(name, "")
        if not (version == "0.14.0" if baseline else version.startswith("1.")):
            raise RuntimeError(f"Expected {'baseline 0.14.0' if baseline else '1.x'} {name}, installed {version!r}")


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


def versioned_archive(source: Path, destination: Path, version: str) -> str:
    """Make two temporary package versions without changing the maintained checkout."""
    marker = f"symple archive update acceptance: {version}"
    with tarfile.open(source, mode="r:") as original, tarfile.open(destination, mode="w:") as output:
        for member in original.getmembers():
            exported = original.extractfile(member) if member.isfile() else None
            if exported is None:
                output.addfile(member)
                continue
            content = exported.read()
            name = PurePosixPath(member.name).as_posix().removeprefix("./")
            if name == "composer.json":
                manifest = json.loads(content)
                manifest["version"] = version
                content = (json.dumps(manifest, indent=4) + "\n").encode()
            elif name == "INSTRUCTIONS.md" or fnmatch.fnmatch(name, "skills/*/SKILL.md"):
                content += f"\n\n<!-- {marker} -->\n".encode()
            entry = copy.copy(member)
            entry.size = len(content)
            output.addfile(entry, io.BytesIO(content))
    return marker


def published_commit(version: str) -> str | None:
    """Resolve a lightweight or annotated release tag, also in a shallow checkout with no tags."""
    ref = f"refs/tags/{version}"
    local = subprocess.run(["git", "rev-parse", "--verify", "--quiet", ref + "^{commit}"], cwd=ROOT,
                           text=True, stdout=subprocess.PIPE, check=False)
    if local.returncode == 0:
        return local.stdout.strip()
    lookup = subprocess.run(["git", "ls-remote", "--tags", UPSTREAM, ref, ref + "^{}"], cwd=ROOT,
                            text=True, stdout=subprocess.PIPE, check=False)
    if lookup.returncode:
        return None
    refs = {name: sha for sha, name in (line.split() for line in lookup.stdout.splitlines())}
    return refs.get(ref + "^{}", refs.get(ref))


def _first_changelog_release(changelog: str) -> str | None:
    for line in changelog.splitlines():
        if not line.startswith("## ["):
            continue
        close = line.find("]", 4)
        if close == -1:
            continue
        candidate = line[4:close]
        if not _is_release_number(candidate):
            continue
        rest = line[close + 1:]
        if rest == "" or (rest.startswith(" - ") and _is_iso_date(rest[3:])):
            return candidate
    return None


def release_target(changelog: str, revision: str, requested: str | None) -> str:
    """Choose the Composer identity for the archived commit."""
    declared = _first_changelog_release(changelog)
    if requested is not None:
        if requested != "dev-candidate" and not _is_release_number(requested):
            raise RuntimeError("--target-version must be a release number X.Y.Z or dev-candidate")
        return requested
    if declared is None:
        return "dev-candidate"
    released = published_commit(declared)
    return declared if released is None or released == revision else "dev-candidate"


def archive_repository(archive: Path, *, version: str | None = None) -> dict:
    with tarfile.open(archive, mode="r:") as package:
        exported = package.extractfile("composer.json")
        if exported is None:
            raise RuntimeError("Archive Composer metadata cannot be read")
        dependency = json.load(exported)
    if version is not None:
        dependency["version"] = version
    dependency["dist"] = {"type": "tar", "url": archive.as_uri(),
                          "shasum": hashlib.sha1(archive.read_bytes(), usedforsecurity=False).hexdigest()}
    return {"type": "package", "package": dependency}


def write_consumer_skills(application: Path) -> dict[str, bytes]:
    sources = {}
    for name in CONSUMER_SKILL_NAMES:
        path = application / "project-skills" / name / "SKILL.md"
        path.parent.mkdir(parents=True)
        sources[name] = (f"---\nname: {name}\ndescription: Application-specific {name} instructions.\n---\n"
                         f"Follow this application's {name} procedure.\n").encode()
        path.write_bytes(sources[name])
    return sources


def check_skills(application: Path, php: str, consumer_sources: dict[str, bytes], marker: str | None = None) -> None:
    listed = json.loads(execute("mate.skills-list", [php, "vendor/bin/mate", "skills:list", "--format=json"],
                                application, capture=True))
    expected = {("_custom", name) for name in consumer_sources} | {(PACKAGE_NAME, f"symple-{name}") for name in CONSUMER_SKILL_NAMES}
    skills = [skill for skill in listed["skills"] if skill["package"] in ("_custom", PACKAGE_NAME)]
    if {(skill["package"], skill["original_name"]) for skill in skills} != expected:
        raise RuntimeError("Mate must list the application skills and the three symple skills under their respective owners")
    for skill in skills:
        name = skill["original_name"]
        installed = f"mate-{name}"
        if skill["installed_name"] != installed or not skill["enabled"] or skill["status"] != "ok":
            raise RuntimeError(f"Mate did not install a healthy, enabled {installed}")
        if skill["package"] == "_custom":
            source = consumer_sources[name]
            if (application / "project-skills" / name / "SKILL.md").read_bytes() != source:
                raise RuntimeError(f"Mate changed the application's {name} source")
        else:
            source = (application / "vendor" / PACKAGE_NAME / "skills" / name / "SKILL.md").read_bytes()
            if marker is not None and marker.encode() not in source:
                raise RuntimeError(f"Packaged {name} has the wrong archive version")
        content = source.replace(f"\nname: {name}\n".encode(), f"\nname: {installed}\n".encode(), 1)
        for target in (".agents/skills", ".claude/skills"):
            if (application / target / installed / "SKILL.md").read_bytes() != content:
                raise RuntimeError(f"Mate installed the wrong content in {target}/{installed}")

    skill_names = {skill[key] for skill in skills for key in ("original_name", "installed_name")}
    for installed, targets in {
        "mate-symple-build": {"mate-symple-verify"},
    }.items():
        guidance = (application / ".agents/skills" / installed / "SKILL.md").read_text()
        references = _extract_inline_code_spans(guidance) & skill_names
        if references != targets:
            raise RuntimeError(f"{installed} refers to {sorted(references)}; expected {sorted(targets)}")


@operation("consumer.agent-handoff")
def check_install_handoff(application: Path, php: str, consumer_sources: dict[str, bytes], marker: str) -> None:
    """Read what a new agent sees without running init or discovery to repair the installation."""
    mate = [php, "vendor/bin/mate"]
    instructions = (application / "AGENTS.md").read_text()
    _, managed, _ = instruction_sections(instructions)
    if "mate/AGENT_INSTRUCTIONS.md" not in managed or PACKAGE_NAME not in managed:
        raise RuntimeError("The project's agent instructions do not lead to the installed symple extension")
    guidance = (application / "mate/AGENT_INSTRUCTIONS.md").read_text()
    if PACKAGE_INSTRUCTIONS_HEADING not in guidance or marker not in guidance:
        raise RuntimeError("Composer did not publish this archive's symple instructions")
    check_mate_tools(application, mate)
    check_mate_application(application, mate, "vendor", "vendor/bin")
    check_skills(application, php, consumer_sources, marker)
    print("Install: the project instructions lead to working symple tools and three skills immediately after Composer finishes.")


def check_mate_tools(application: Path, mate: list[str]) -> None:
    """Mate discovers every symple tool with a schema, and the read-only defaults hold through its transport."""
    def call(name: str, operation_name: str, *arguments: str) -> dict:
        result = operation_result(execute(f"mate.{name}", [*mate, "tools:call", name, *arguments, "--format=json"],
                                          application, capture=True), operation_name)
        if result is None:
            raise RuntimeError(f"Mate returned no {operation_name} result for {name}")
        return result

    tools = json.loads(execute("mate.tools-list", [*mate, "tools:list", "--format=json"], application, capture=True))["tools"]
    owned = sorted(name for name, tool in tools.items() if tool.get("extension") == PACKAGE_NAME)
    if owned != sorted(MATE_TOOLS):
        raise RuntimeError(f"Mate discovered symple tools {owned}; expected {sorted(MATE_TOOLS)}")
    for name in MATE_TOOLS:
        schema = json.loads(execute(f"mate.inspect-{name}", [*mate, "tools:inspect", name, "--format=json"],
                                    application, capture=True))
        if schema.get("name") != name or not isinstance(schema.get("input_schema"), dict):
            raise RuntimeError(f"Mate did not describe the input schema of {name}")
        if name == "symple_setup":
            properties = schema["input_schema"].get("properties", {})
            if (properties.get("saveProjectTrust", {}).get("type") != "boolean"
                    or "saveProjectTrust" in schema["input_schema"].get("required", [])
                    or {"install", "trustProjectCode"} & set(properties)):
                raise RuntimeError("symple_setup must take an optional saveProjectTrust and no execution or install flags")
        if name == "symple_resolve_service":
            properties = schema["input_schema"].get("properties", {})
            if properties.get("query", {}).get("type") != "string" or "query" not in schema["input_schema"].get("required", []):
                raise RuntimeError("symple_resolve_service must require a string query parameter")
        if name == "symple_graph":
            properties = schema["input_schema"].get("properties", {})
            if properties.get("action", {}).get("type") != "string" or properties.get("query", {}).get("type") != "string":
                raise RuntimeError("symple_graph must expose string action and query parameters")
        if name == "symple_docs":
            properties = schema["input_schema"].get("properties", {})
            if properties.get("action", {}).get("type") != "string" or properties.get("path", {}).get("type") != "string":
                raise RuntimeError("symple_docs must expose string action and path parameters")
        if name == "symple_ast":
            properties = schema["input_schema"].get("properties", {})
            if properties.get("language", {}).get("type") != "string":
                raise RuntimeError("symple_ast must expose a string language parameter")
        if name == "symple_intel":
            properties = schema["input_schema"].get("properties", {})
            if properties.get("action", {}).get("type") != "string" or properties.get("targets", {}).get("type") != "string":
                raise RuntimeError("symple_intel must expose string action and targets parameters")
        if name == "symple_refactor":
            properties = schema["input_schema"].get("properties", {})
            required = set(schema["input_schema"].get("required", []))
            if (properties.get("action", {}).get("type") != "string"
                    or properties.get("apply", {}).get("type") != "boolean"
                    or not {"action", "from", "to"}.issubset(required)):
                raise RuntimeError("symple_refactor must require action/from/to strings and expose an optional boolean apply")
    setup = call("symple_setup", "setup")
    if (setup["data"]["mode"] != "plan" or setup["data"]["mcp_binding"]["requested_saved_project_trust"]
            or setup["changes"] or setup["data"]["executions"]):
        raise RuntimeError("Mate's default setup must be a plan that saves no trust, changes nothing and executes nothing")
    detach = call("symple_detach", "detach")
    if detach["data"]["mode"] != "plan" or detach["changes"]:
        raise RuntimeError("Mate's default detach must be a plan without changes")
    native = call("symple_tools", "tools")
    if native["status"] != "incomplete" or native["data"]["project_code_executed"]:
        raise RuntimeError("Mate's native tool discovery must refuse to run project code without trust")
    resolved = call("symple_resolve_service", "resolve-service", "--query=App\\Kernel")
    if resolved["status"] != "incomplete" or resolved["data"]["complete"] is not False:
        raise RuntimeError("Mate's symple_resolve_service must report incomplete before preparation")
    graph = call("symple_graph", "graph", "--action=summary")
    if graph["status"] != "incomplete" or graph["data"]["complete"] is not False:
        raise RuntimeError("Mate's symple_graph must report incomplete before preparation")
    docs = call("symple_docs", "docs", "--action=list")
    if docs["status"] != "completed" or docs["data"]["total"] < 1:
        raise RuntimeError("Mate's symple_docs must list project Markdown docs live before preparation")
    ast_yaml = call("symple_ast", "ast", "--language=yaml")
    if ast_yaml["status"] != "completed" or ast_yaml["data"]["files_scanned"] < 1:
        raise RuntimeError("Mate's symple_ast must query Symfony YAML config live before preparation")
    intel = call("symple_intel", "intel", "--action=briefing")
    if intel["status"] != "incomplete" or intel["data"]["complete"] is not False:
        raise RuntimeError("Mate's symple_intel briefing must report incomplete before preparation")
    evolution = call("symple_intel", "intel", "--action=evolution")
    if evolution["status"] != "completed" or evolution["data"]["total_snapshots"] != 0:
        raise RuntimeError("Mate's symple_intel evolution must succeed cleanly with 0 snapshots before preparation")
    refactor = call("symple_refactor", "refactor", "--action=rename-route", "--from=development_home", "--to=development_landing")
    if refactor["status"] != "completed" or refactor["data"]["applied"] is not False or refactor["data"]["preview"] is not True:
        raise RuntimeError("Mate's symple_refactor must default to an AST-verified dry-run preview without modifying disk")


def check_mate_application(application: Path, mate: list[str], vendor: str, binaries: str) -> None:
    result = operation_result(execute("mate.inspect", [*mate, "tools:call", "symple_project", "--format=json"],
                                      application, capture=True), "inspect")
    if not result or result["status"] != "completed":
        raise RuntimeError(f"Mate could not inspect the application: {result}")
    data = result["data"]
    if (data["root"], data["vendor_directory"], data["bin_directory"]) != (str(application), vendor, binaries):
        raise RuntimeError("Mate inspected a different project or ignored its Composer directories")


def add_autoload_markers(application: Path, manifest: dict) -> None:
    """Exercise unrelated root and dependency files in a consumer without application scripts."""
    dependency = application / "local-package"
    dependency.mkdir()
    package = {"name": "consumer/local-package", "version": "1.0.0"}
    for directory, metadata in ((application, manifest), (dependency, package)):
        metadata.setdefault("autoload", {}).setdefault("files", []).append("bootstrap.php")
        (directory / "bootstrap.php").write_text("""<?php
if (is_file(__DIR__.'/autoload.marker')) {
    file_put_contents(__DIR__.'/autoload.marker', 'loaded');
}
""")
    (dependency / "composer.json").write_text(json.dumps(package, indent=4) + "\n")
    manifest["require"][package["name"]] = package["version"]
    manifest["repositories"].append({"type": "path", "url": dependency.name, "options": {"symlink": True}})


def check_automatic_hooks(name: str, arguments: list[str], application: Path) -> None:
    # Observe only Composer's automatic hooks. CLI, Mate and Symfony commands load the application separately.
    markers = (application / "autoload.marker", application / "local-package/autoload.marker")
    for marker in markers:
        marker.write_text("")
    execute(name, [*composer_command(), *arguments, "--prefer-dist", "--no-interaction", "--no-progress"], application)
    if loaded := [str(path.relative_to(application)) for path in markers if path.read_text()]:
        raise RuntimeError(f"{name} ran unrelated Composer autoload.files during automatic setup: {loaded}")
    execute("autoload.control", [os.environ.get("PHP_BIN", "php"), "-r", "require 'vendor/autoload.php';"], application)
    for marker in markers:
        if marker.read_text() != "loaded":
            raise RuntimeError(f"The application autoloader did not exercise {marker.relative_to(application)}")
        marker.unlink()


@operation("consumer.update")
def check_update(application: Path, archive: Path, old_marker: str,
                 new_marker: str, consumer_sources: dict[str, bytes]) -> None:
    instructions = application / "AGENTS.md"
    custom_instructions = consumer_instruction_parts(instructions.read_text())
    panel = application / "templates/panel.html.twig"
    panel_content = panel.read_bytes()
    manifest = json.loads((application / "composer.json").read_text())
    manifest["repositories"][0] = archive_repository(archive)
    (application / "composer.json").write_text(json.dumps(manifest, indent=4) + "\n")
    check_automatic_hooks("composer.update", ["update", PACKAGE_NAME], application)
    installed = application / "vendor" / PACKAGE_NAME
    metadata = json.loads((application / "vendor/composer/installed.json").read_text())
    installed_package = next(package for package in metadata["packages"] if package["name"] == PACKAGE_NAME)
    if installed.is_symlink() or installed_package["version"] != "0.0.1" or installed_package.get("installation-source") != "dist":
        raise RuntimeError("Composer update did not install the newer archive as a regular distribution")
    if installed_package.get("dist", {}).get("url") != archive.as_uri():
        raise RuntimeError("Installed package metadata does not identify the newer archive")
    if json.loads((installed / "composer.json").read_text()).get("version") != "0.0.1":
        raise RuntimeError("Updated package files do not match Composer's installed version")
    check_mate_versions(application)
    php = os.environ.get("PHP_BIN", "php")
    check_skills(application, php, consumer_sources, new_marker)
    guidance = (application / "mate/AGENT_INSTRUCTIONS.md").read_text()
    if new_marker not in guidance or old_marker in guidance:
        raise RuntimeError("The updated package's Mate refresh did not replace old agent instructions")
    if consumer_instruction_parts(instructions.read_text()) != custom_instructions:
        raise RuntimeError("Composer update changed consumer-owned instructions")
    if panel.read_bytes() != panel_content:
        raise RuntimeError("Composer update changed an application-owned template")
    inspected = operation_result(execute("mate.inspect", [php, "vendor/bin/mate", "tools:call", "symple_project",
                                         "--format=json"], application, capture=True), "inspect")
    if inspected is None or inspected.get("status") != "completed" or inspected.get("reference", {}).get("version") != "0.0.1":
        raise RuntimeError("The updated Mate tool does not report the newly installed package version")
    render_pages(application, php, "dev", PANEL_PAGE)
    print("Update: Composer refreshed Mate guidance, skills and package version while preserving application files.")


@operation("consumer.browser-diagnostics")
def check_browser_diagnostics(application: Path, installed: Path, php: str, mate: list[str]) -> None:
    recorder = installed / BROWSER_DIAGNOSTICS_MODULE
    path = "var/browser-diagnostics/sample-workflow/browser-diagnostics.json"
    artifact = application / path
    artifact.parent.mkdir(parents=True, exist_ok=True)
    url = "http://127.0.0.1:8765/panel?page=1"
    responses = [
        {"requestId": 1, "token": "a1b2c3", "method": "GET", "url": url, "status": 200, "turboFrame": "development-panel"},
        {"requestId": 2, "token": "d4e5f6", "method": "GET", "url": url, "status": 200, "turboFrame": None},
    ]
    request_failures = [
        {"requestId": 2, "method": "GET", "url": url, "turboFrame": None, "error": "net::ERR_ABORTED"},
    ]
    page_errors = [{"name": "AbortError", "message": "signal is aborted without reason", "stack": None}]
    capture = """
import { EventEmitter } from 'node:events';
import { pathToFileURL } from 'node:url';
const [recorder, path, scenario] = process.argv.slice(1);
process.env.PROFILER_COLLECT = '1';
const { recordBrowserDiagnostics } = await import(pathToFileURL(recorder).href);
const { responses, requestFailures, pageErrors } = JSON.parse(scenario);
const context = new EventEmitter();
const requests = new Map();
await recordBrowserDiagnostics({ context, baseURL: 'http://127.0.0.1:8765' }, async () => {
    for (const response of responses) {
        const request = {
            method: () => response.method,
            url: () => response.url,
            headers: () => ({ 'turbo-frame': response.turboFrame }),
            failure: () => ({ errorText: requestFailures.find(({ requestId }) => requestId === response.requestId)?.error }),
        };
        requests.set(response.requestId, request);
        context.emit('response', {
            headers: () => ({ 'x-debug-token': response.token }),
            url: request.url,
            request: () => request,
            status: () => response.status,
        });
    }
    for (const failure of requestFailures) context.emit('requestfailed', requests.get(failure.requestId));
    context.emit('weberror', { error: () => ({ name: 'Error', message: 'a'.repeat(1024 * 1024) }) });
    for (const error of pageErrors) context.emit('weberror', { error: () => error });
}, { outputPath: () => path, attach: async () => {} });
"""
    scenario = json.dumps({"responses": responses, "requestFailures": request_failures, "pageErrors": page_errors})
    execute("browser.record-diagnostics", ["node", "--input-type=module", "-e", capture,
                                          str(recorder), str(artifact), scenario], application)
    cli = json.loads(execute("symple.browser-diagnostics", [php, "vendor/bin/symple", "browser-diagnostics", path, "--format=json"],
                             application, capture=True))
    expected_responses = [response | {"profileUri": f"symfony-profiler://profile/{response['token']}"}
                          for response in responses]
    data = cli.get("data", {})
    if (cli.get("operation") != "browser-diagnostics" or cli.get("status") != "completed"
            or data.get("artifact") != path or data.get("version") != 1
            or data.get("responses") != expected_responses or data.get("requestFailures") != request_failures
            or data.get("pageErrors") != page_errors
            or data.get("dropped") != {"responses": 0, "requestFailures": 0, "pageErrors": 1}):
        raise RuntimeError("The installed CLI did not correlate the captured requests and report the dropped oversized error")
    payload = json.loads(execute("mate.browser-diagnostics", [*mate, "tools:call", "symple_browser_diagnostics", f"--path={path}", "--format=json"],
                                 application, capture=True))
    if payload.get("untrusted_data") != cli:
        raise RuntimeError("The installed Mate tool did not return the CLI's browser diagnostics as untrusted data")
    print("Verified the installed browser recorder import and request correlation through CLI and Mate.")


@operation("fixture.export")
def create_consumer_fixture(application: Path, revision: str) -> dict:
    """Export the committed Symfony application with no installed dependencies or initialized Mate."""
    fixture = FIXTURE.relative_to(ROOT)
    tracked = execute("git.list-fixture", ["git", "ls-tree", "-rz", revision, "--", fixture.as_posix()], ROOT, capture=True)
    fixture_files = list(filter(None, tracked.split("\0")))
    if not fixture_files:
        raise RuntimeError(f"No consumer fixture found at {revision}:{fixture}")
    for entry in fixture_files:
        metadata, filename = entry.split("\t", 1)
        mode, _, blob = metadata.split()
        source = Path(filename).relative_to(fixture)
        if source in (Path("mate/config.php"), Path("composer.lock")):
            continue
        destination = application / source
        destination.parent.mkdir(parents=True, exist_ok=True)
        destination.write_bytes(subprocess.check_output(["git", "cat-file", "blob", blob], cwd=ROOT))
        if mode == "100755":
            destination.chmod(0o755)
    (application / ".env.local").write_text("APP_SECRET=" + secrets.token_hex(32) + "\n")
    manifest = json.loads((application / "composer.json").read_text())
    if manifest.get("minimum-stability") != "beta" or manifest.get("prefer-stable") is not True:
        raise RuntimeError("The archive consumer must accept beta releases and prefer stable versions")
    if set(manifest["require-dev"]) != {PACKAGE_NAME}:
        raise RuntimeError("The fresh archive consumer must get all development tools from its single symple requirement")
    return manifest


@operation("consumer.manual-setup")
def check_manual_setup(application: Path, manifest: dict, php: str) -> None:
    """An explicit opt-out survives Composer installs before and after manual Mate initialization."""
    import environment_acceptance as environment

    application.mkdir()
    manual = copy.deepcopy(manifest)
    manual["extra"]["symple"] = {"auto-setup": False}
    manual["require-dev"][PACKAGE_NAME] = "0.0.*"
    (application / "composer.json").write_text(json.dumps(manual, indent=4) + "\n")
    for name in ("AGENTS.md", "CLAUDE.md"):
        (application / name).write_text(f"# Project rules for {name}\n")
    before = environment.snapshot(application)
    install = [*composer_command(), "install", "--prefer-dist", "--no-interaction", "--no-progress"]
    execute("composer.install-manual", install, application)
    after = environment.snapshot(application)
    del after["composer.lock"]
    if after != before or any(os.path.lexists(application / path) for path in (".symple", "mate", "mago.toml")):
        raise RuntimeError("Opting out of automatic setup changed project files during installation")
    preview = environment.operation(application, php, "setup")
    if preview["data"]["config"]["auto_setup"] is not False or preview["changes"]:
        raise RuntimeError("The setup preview ignored the project's opt-out")
    environment.operation(application, php, "setup", "--apply")
    if not (application / ".symple/mcp.json").is_file() or not (application / "mago.toml").is_file():
        raise RuntimeError("Opting out of automatic setup prevented an explicit setup")
    execute("mate.init", [php, "vendor/bin/mate", "init", "--no-interaction"], application)
    (application / "AGENTS.md").write_text("# Instructions maintained outside Mate\n")
    before = environment.snapshot(application)
    execute("composer.reinstall-manual", install, application)
    if environment.snapshot(application) != before:
        raise RuntimeError("Composer refreshed an initialized Mate project despite the explicit opt-out")


@operation("consumer-lifecycle")
def check_consumer(archive: Path, temporary: Path, revision: str, *, providers: bool = False) -> None:
    import environment_acceptance as environment

    application = temporary / "consumer"
    manifest = create_consumer_fixture(application, revision)
    manifest_path = application / "composer.json"
    first_archive = temporary / "symple-0.0.0.tar"
    second_archive = temporary / "symple-0.0.1.tar"
    old_marker = versioned_archive(archive, first_archive, "0.0.0")
    new_marker = versioned_archive(archive, second_archive, "0.0.1")
    manifest["repositories"] = [archive_repository(first_archive)]
    # Composer accepts both of these relative spellings. Setup and preparation must agree.
    manifest["config"]["vendor-dir"] = "./vendor"
    manifest["autoload"]["psr-4"]["App\\"] = "./src/"
    del manifest["require-dev"][PACKAGE_NAME]
    php = os.environ.get("PHP_BIN", "php")
    manual = temporary / "manual"
    check_manual_setup(manual, manifest, php)
    discard_passed_scenario(manual)
    add_autoload_markers(application, manifest)
    manifest["extra"]["ai-mate"]["skills"] = ["project-skills"]
    consumer_sources = write_consumer_skills(application)
    manifest_path.write_text(json.dumps(manifest, indent=4) + "\n")
    custom_instructions = "# Consumer instructions\n\nThe adoption history for minspec/symple belongs to this application.\n"
    instructions_path = application / "AGENTS.md"
    instructions_path.write_text(custom_instructions)
    (application / "CLAUDE.md").write_text("# Application conventions\n\nKeep the project's panel layout.\n")
    check_automatic_hooks("composer.require", ["require", "--dev", f"{PACKAGE_NAME}:0.0.*"], application)
    after = json.loads(manifest_path.read_text())
    if after["require"] != manifest["require"] or set(after["require-dev"]) != {PACKAGE_NAME}:
        raise RuntimeError("Requiring minspec/symple changed application dependency roots beyond the dev package itself")
    installed = application / "vendor" / PACKAGE_NAME
    if installed.is_symlink() or not installed.is_dir():
        raise RuntimeError("Independent consumer must install the archive, not a source symlink")
    environment.check_automatic_setup(application, php)
    if not (application / "CLAUDE.md").read_text().startswith("# Application conventions\n\nKeep the project's panel layout.\n"):
        raise RuntimeError("Mate initialization replaced the consumer's existing CLAUDE.md instructions")
    check_mate_versions(application)
    execute("mago.help", ["vendor/bin/symple-mago", "--help"], application)
    mate = [php, "vendor/bin/mate"]
    # Verify the first task before any explicit setup, Mate initialization or discovery.
    check_install_handoff(application, php, consumer_sources, old_marker)
    # A repeated install with an incomplete Mate scaffold must initialize and rediscover the extension.
    (application / "mate/extensions.php").unlink()
    check_automatic_hooks("composer.reinstall", ["install"], application)
    check_mate_application(application, mate, "vendor", "vendor/bin")
    environment.setup(application, php)
    first_instructions = instructions_path.read_text()
    if not first_instructions.startswith(custom_instructions):
        raise RuntimeError("Mate initialization replaced the consumer's existing instructions")
    expected_instructions = first_instructions + "\nConsumer-owned trailing instructions.\n"
    instructions_path.write_text(expected_instructions)
    environment.repeat_setup(application, php)
    execute("mate.init", [*mate, "init", "--no-interaction"], application)
    if consumer_instruction_parts(instructions_path.read_text()) != consumer_instruction_parts(expected_instructions):
        raise RuntimeError("Repeated initialization changed consumer-owned instructions")

    check_browser_diagnostics(application, installed, php, mate)
    check_update(application, second_archive, old_marker, new_marker, consumer_sources)
    environment.exercise(application, php)
    if providers:
        execute("provider.check", ["uv", "run", "--script", str(ROOT / "dev/check-mago.py"),
                 "--application", str(application), "--launcher", str(application / "vendor/bin/symple-mago")], ROOT)

    with operation("consumer.production"):
        execute("composer.install-no-dev", [*composer_command(), "install", "--no-dev", "--prefer-dist",
                                            "--no-interaction", "--no-progress"], application)
        production_packages = {item["name"] for item in json.loads(
            (application / "vendor/composer/installed.json").read_text())["packages"]}
        remaining = (environment.NON_FLEX_DEBUG_PACKAGES | {PACKAGE_NAME}) & production_packages
        if remaining or installed.exists():
            raise RuntimeError("Development tools remain after --no-dev: " + ", ".join(sorted(remaining or {PACKAGE_NAME})))
        execute("symfony.clear-prod-cache", [php, "bin/console", "cache:clear", "--env=prod",
                                             "--no-debug", "--no-interaction"], application)
        render_pages(application, php, "prod", FIXTURE_PAGES | PANEL_PAGE)
    print("Production: the deployed application renders with development dependencies omitted.")

    # Restore the dev installation from its lock before testing permanent removal.
    check_automatic_hooks("composer.restore-dev", ["install"], application)
    check_removal(application, php, consumer_sources, new_marker)


def render_pages(application: Path, php: str, environment: str, pages: dict[str, str]) -> None:
    render = r"""
require 'vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv('.env');
$kernel = new App\Kernel($argv[1], false);
foreach (json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR) as $path => $marker) {
    $request = Symfony\Component\HttpFoundation\Request::create($path);
    $response = $kernel->handle($request);
    if (200 !== $response->getStatusCode() || !str_contains($response->getContent(), $marker)) {
        fwrite(STDERR, $argv[1].' consumer did not render '.$path.' with '.$marker.PHP_EOL);
        exit(1);
    }
    $kernel->terminate($request, $response);
}
$kernel->shutdown();
"""
    execute("symfony.render", [php, "-r", render, environment, json.dumps(pages)], application)


@operation("consumer.remove")
def check_removal(application: Path, php: str, consumer_sources: dict[str, bytes], marker: str) -> None:
    """Remove minspec/symple from an app that elects to keep its own Mate, Maker and native Mago integrations."""
    mate = [php, "vendor/bin/mate"]
    inspected = operation_result(execute("mate.inspect", [*mate, "tools:call", "symple_project", "--format=json"],
                                         application, capture=True), "inspect")
    if not inspected or inspected.get("reference", {}).get("version") != "0.0.1":
        raise RuntimeError("Removal must start with a working, updated symple installation")
    check_skills(application, php, consumer_sources, marker)
    execute("composer.retain-app-tools", [*composer_command(), "require", "--dev", "symfony/ai-mate",
            "symfony/ai-symfony-mate-extension", "symfony/maker-bundle", "carthage-software/mago",
            "--no-interaction", "--no-progress"], application)
    manifest_path = application / "composer.json"
    manifest = json.loads(manifest_path.read_text())
    expected_dev = manifest["require-dev"].copy()
    del expected_dev[PACKAGE_NAME]
    agent_files = {"AGENTS.md": "AI_MATE_INSTRUCTIONS", "CLAUDE.md": "AI_MATE_AGENTS_IMPORT"}
    owned_text = {name: consumer_instruction_parts((application / name).read_text(), block)
                  for name, block in agent_files.items()}
    retained = [application / "templates/panel.html.twig", application / "mate/config.php"]
    mirrors = [application / ".agents/skills", application / ".claude/skills"]
    for name in consumer_sources:
        retained.append(application / "project-skills" / name / "SKILL.md")
        retained.extend(directory / f"mate-{name}/SKILL.md" for directory in mirrors)
    before = {path: path.read_bytes() for path in retained}

    import environment_acceptance as environment
    environment.detach(application, php)
    execute("composer.remove", [*composer_command(), "remove", "--dev", PACKAGE_NAME,
                                "--no-interaction", "--no-progress"], application)

    remaining = json.loads(manifest_path.read_text())
    if remaining["require"] != manifest["require"] or remaining["require-dev"] != expected_dev:
        raise RuntimeError("Removal changed unrelated application dependencies or retained minspec/symple")
    lock = json.loads((application / "composer.lock").read_text())
    installed = json.loads((application / "vendor/composer/installed.json").read_text())
    for packages in (lock["packages"], lock["packages-dev"], installed["packages"]):
        retained_tools = {PACKAGE_NAME, "symfony/debug-pack", "symfony/ai-monolog-mate-extension",
                          "byte-kitsune/mago-symfony-wiring"} & {p["name"] for p in packages}
        if retained_tools:
            raise RuntimeError("Composer retained symple-only dependencies after removal: " + ", ".join(sorted(retained_tools)))
    for name in (f"vendor/{PACKAGE_NAME}", "vendor/bin/symple", "vendor/bin/symple-mago"):
        if os.path.lexists(application / name):
            raise RuntimeError(f"Removal left a package entry at {name}")

    tools = json.loads(execute("mate.tools-list", [*mate, "tools:list", "--format=json"], application, capture=True))["tools"]
    if "symfony-service-detail" not in tools or any(name.startswith("symple_") for name in tools):
        raise RuntimeError("The remaining Mate installation lost Symfony tools or still advertises symple tools")
    skills = json.loads(execute("mate.skills-list", [*mate, "skills:list", "--format=json"], application, capture=True))["skills"]
    if any(skill["package"] == PACKAGE_NAME for skill in skills):
        raise RuntimeError("Mate still advertises skills owned by the removed extension")
    for directory in mirrors:
        for name in CONSUMER_SKILL_NAMES:
            if os.path.lexists(directory / f"mate-symple-{name}"):
                raise RuntimeError(f"Removal left a generated symple skill in {directory.name}: {name}")
    _, managed, _ = instruction_sections((application / "AGENTS.md").read_text())
    if marker in (application / "mate/AGENT_INSTRUCTIONS.md").read_text() or PACKAGE_NAME in managed:
        raise RuntimeError("Agent instructions still advertise the removed archive")
    for name, block in agent_files.items():
        if consumer_instruction_parts((application / name).read_text(), block) != owned_text[name]:
            raise RuntimeError(f"Removing minspec/symple changed application-owned instructions in {name}")
    for path, content in before.items():
        if path.read_bytes() != content:
            raise RuntimeError(f"Removing minspec/symple changed application-owned content: {path.relative_to(application)}")
    environment.check_detached_tools(application, php)
    execute("symfony.clear-dev-cache", [php, "bin/console", "cache:clear", "--env=dev", "--no-debug", "--no-interaction"], application)
    render_pages(application, php, "dev", PANEL_PAGE)
    print("Removal: the package, binaries and Mate integration are gone; application skills, instructions and templates are preserved.")


@operation("symple.verify-installed-version")
def check_consumer_version(application: Path, repository: dict, php: str) -> None:
    expected = repository["package"]
    locked = json.loads((application / "composer.lock").read_text())["packages-dev"]
    package = next((item for item in locked if item["name"] == PACKAGE_NAME), {})
    if package.get("version") != expected["version"] or package.get("dist") != expected["dist"]:
        raise RuntimeError(f"The lock does not identify the expected {PACKAGE_NAME} {expected['version']} archive")
    inspected = json.loads(execute("symple.inspect", [php, "vendor/bin/symple", "inspect", "--format=json"],
                                   application, capture=True))
    if inspected.get("status") != "completed" or inspected.get("reference", {}).get("version") != expected["version"]:
        raise RuntimeError(f"The installed symple CLI did not identify itself as {expected['version']}")
    print(f"Confirmed {PACKAGE_NAME} {expected['version']} in composer.lock and the installed symple CLI.", flush=True)


def check_mate_upgrade(candidate: dict, application: Path) -> None:
    """Install minspec/symple into an initialized Mate 0.14 project and preserve owned files and overrides."""
    application.mkdir()
    manifest = {
        "name": "example/mate-upgrade",
        "type": "project",
        "require-dev": dict.fromkeys(LEGACY_MATE_PACKAGES, "0.14.0"),
        "repositories": [candidate],
        "config": {"allow-plugins": {"symfony/ai-mate-composer-plugin": True}},
        "minimum-stability": "stable",
        "prefer-stable": True,
    }
    manifest_path = application / "composer.json"
    manifest_path.write_text(json.dumps(manifest, indent=4) + "\n")
    roots = {"AGENTS.md": "AI_MATE_INSTRUCTIONS", "CLAUDE.md": "AI_MATE_AGENTS_IMPORT"}
    for name in roots:
        (application / name).write_text(f"# Project rules for {name}\n")
    composer = composer_command()
    mate = [os.environ.get("PHP_BIN", "php"), "vendor/bin/mate"]
    options = ["--prefer-dist", "--no-interaction", "--no-progress"]
    execute("composer.install", [*composer, "install", *options], application)
    check_mate_versions(application, baseline=True)
    execute("mate.init", [*mate, "init", "--no-interaction"], application)
    execute("composer.dump-autoload", [*composer, "dump-autoload", "--no-interaction"], application)
    execute("mate.discover", [*mate, "discover", "--no-interaction"], application)
    execute("mate.override-skill", [*mate, "skills:override", "system-information", "--no-interaction"], application)
    override = application / "mate/skills/system-information/SKILL.md"
    override_marker = b"\nUse this application's system checks.\n"
    override.write_bytes(override.read_bytes() + override_marker)
    execute("mate.discover", [*mate, "discover", "--no-interaction"], application)
    owned = {}
    for name, block in roots.items():
        path = application / name
        content = path.read_text()
        if not content.startswith(f"# Project rules for {name}\n"):
            raise RuntimeError(f"Mate initialization replaced {name}")
        path.write_text(content + f"\nTrailing project rules for {name}.\n")
        owned[name] = consumer_instruction_parts(path.read_text(), block)
    files = [override, *(application / target / "mate-system-information/SKILL.md"
                         for target in (".agents/skills", ".claude/skills"))]
    before = {path: path.read_bytes() for path in files}
    if any(override_marker not in content for content in before.values()):
        raise RuntimeError("The customized 0.14 skill was not installed before the upgrade")

    manifest = json.loads(manifest_path.read_text())
    target = candidate["package"]["version"]
    manifest["repositories"] = [candidate]
    manifest["minimum-stability"] = "beta"
    manifest["prefer-stable"] = True
    manifest["config"]["allow-plugins"][PACKAGE_NAME] = True
    manifest["config"]["allow-plugins"]["carthage-software/mago"] = True
    for name in LEGACY_MATE_PACKAGES:
        if name in manifest["require-dev"]:
            manifest["require-dev"][name] = candidate["package"]["require"][name]
    manifest_path.write_text(json.dumps(manifest, indent=4) + "\n")
    execute("composer.require", [*composer, "require", "--dev", f"{PACKAGE_NAME}:{target}",
             "--with-all-dependencies", *options], application)
    check_mate_versions(application)
    check_consumer_version(application, candidate, mate[0])
    check_skills(application, mate[0], {})
    for name, block in roots.items():
        if consumer_instruction_parts((application / name).read_text(), block) != owned[name]:
            raise RuntimeError(f"Mate upgrade changed project-owned content in {name}")
    claude_lines = (application / "CLAUDE.md").read_text().splitlines()
    if not any(line in ("@AGENTS.md", "@./AGENTS.md") for line in claude_lines):
        raise RuntimeError("The upgraded Mate did not retain the CLAUDE.md import of the project's AGENTS.md")
    if any(path.read_bytes() != content for path, content in before.items()):
        raise RuntimeError("Mate upgrade changed the project's skill override or its installed copies")
    skills = json.loads(execute("mate.skills-list", [*mate, "skills:list", "--format=json"], application, capture=True))["skills"]
    if not any(skill["package"] == "symfony/ai-mate" and skill["original_name"] == "system-information"
               and skill["mode"] == "override" and skill["enabled"] and skill["status"] == "ok" for skill in skills):
        raise RuntimeError("The upgraded Mate did not retain the active system-information override")
    source = (application / "vendor" / PACKAGE_NAME / "INSTRUCTIONS.md").read_text().strip()
    published = (application / "mate/AGENT_INSTRUCTIONS.md").read_text()
    if _strip_atx_heading_prefix(source) not in _strip_atx_heading_prefix(published):
        raise RuntimeError("The upgraded Mate did not publish the installed symple guidance")
    print("Existing Mate: installing minspec/symple upgraded Mate while preserving project instructions and the skill override.")


def discard_passed_scenario(*paths: Path) -> None:
    """Remove completed scenario directories between stages so peak scratch size stays bounded while failures stay intact."""
    for path in paths:
        if path.is_dir() and not path.is_symlink():
            shutil.rmtree(path)
        elif path.exists() or path.is_symlink():
            path.unlink()


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--consumer", action="store_true", help="Verify installation, update, no-dev deployment and removal in independent Symfony applications")
    parser.add_argument("--print-target", action="store_true", help="Resolve and print the candidate's Composer version for a reproducible run")
    parser.add_argument("--providers", action="store_true", help="Exercise the installed Mago and Serena providers inside the archive consumer (requires --consumer)")
    parser.add_argument("--target-version", metavar="VERSION", help="Use the maintainer's release number or replay a resolved candidate identity (X.Y.Z or dev-candidate)")
    parser.add_argument("--revision", metavar="SHA", help="Archive this full commit SHA (40- or 64-char hex; defaults to HEAD)")
    arguments = parser.parse_args()
    if arguments.providers and not arguments.consumer:
        parser.error("--providers requires --consumer")
    if arguments.target_version is not None and not (arguments.consumer or arguments.print_target):
        parser.error("--target-version requires --consumer or --print-target")
    if arguments.revision is not None and not _is_commit_sha(arguments.revision):
        parser.error("--revision requires a full 40- or 64-character Git commit SHA")
    revision = execute("git.resolve-revision", ["git", "rev-parse", "--verify", (arguments.revision or "HEAD") + "^{commit}"],
                       ROOT, capture=True).strip()
    target = "dev-candidate"
    if arguments.consumer or arguments.print_target:
        changelog_result = subprocess.run(["git", "show", f"{revision}:CHANGELOG.md"], cwd=ROOT, capture_output=True, text=True)
        changelog = changelog_result.stdout if changelog_result.returncode == 0 else ""
        target = release_target(changelog, revision, arguments.target_version)
        if arguments.print_target:
            print(target)
            return
        print(f"Testing {PACKAGE_NAME} {target} from commit {revision}.", flush=True)
    temporary = Path(tempfile.mkdtemp(prefix="symple-package-"))
    try:
        archive = temporary / "symple.tar"
        execute("archive.export", ["git", "archive", "--format=tar", f"--output={archive}", revision], ROOT)
        count = check_archive(archive, revision)
        print(f"Repository archive verified for {PACKAGE_NAME}: {count} regular files; development files excluded.")
        if arguments.consumer:
            check_consumer(archive, temporary, revision, providers=arguments.providers)
            discard_passed_scenario(temporary / "consumer", temporary / "symple-0.0.0.tar", temporary / "symple-0.0.1.tar")
            candidate = archive_repository(archive, version=target)
            if not arguments.providers:
                import flex_acceptance
                site = json.loads(execute("git.install-guide", ["git", "show", f"{revision}:website/site.json"],
                                          ROOT, capture=True))
                with operation("consumer.fresh-install"):
                    flex_acceptance.check_fresh(temporary / "fresh", os.environ.get("PHP_BIN", "php"), composer_command(),
                                                candidate, site["install"]["command"])
                discard_passed_scenario(temporary / "fresh", temporary / "fresh-production")
                import mate_paths_acceptance
                mate_paths_acceptance.check(temporary / "custom-paths", candidate, os.environ.get("PHP_BIN", "php"),
                                            composer_command(), operation_result, check_mate_application)
                discard_passed_scenario(temporary / "custom-paths")
                flex_acceptance.check(temporary / "flex-consumer", os.environ.get("PHP_BIN", "php"), composer_command(),
                                      candidate, operation_result)
                discard_passed_scenario(temporary / "flex-consumer", *temporary.glob("flex-consumer-*"))
            with operation("existing-mate"):
                check_mate_upgrade(candidate, temporary / "mate-upgrade")
            discard_passed_scenario(temporary / "mate-upgrade")
    except BaseException:
        print(f"Failed package check retained for inspection: {temporary}", file=sys.stderr)
        raise
    else:
        shutil.rmtree(temporary)


if __name__ == "__main__":
    try:
        main()
    except (OSError, RuntimeError, subprocess.CalledProcessError, tarfile.TarError) as error:
        print(f"Package check failed: {error}", file=sys.stderr)
        sys.exit(1)
