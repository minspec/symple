"""Independent shipped Composer archive containment and release-target verification."""
from __future__ import annotations

import copy
import fnmatch
import hashlib
import io
import json
import os
from pathlib import Path, PurePosixPath
import posixpath
import subprocess
import tarfile
from urllib.parse import unquote, urlsplit

from harness.runtime import (
    ARCHIVE_CONF,
    PACKAGE_NAME,
    ROOT,
    UPSTREAM,
    execute,
    is_iso_date,
    is_release_number,
)
from lifecycle_events import operation

DEVELOPMENT_DIRECTORIES = tuple(ARCHIVE_CONF["development_directories"])
DEVELOPMENT_FILES = set(ARCHIVE_CONF["development_files"])
PACKAGE_DIRECTORIES = tuple(ARCHIVE_CONF["package_directories"])
ENTRY_DOCUMENTS = tuple(ARCHIVE_CONF["entry_documents"])
REQUIRED_FILES = tuple(ARCHIVE_CONF["required_files"])
ALLOWED_ROOT_FILES = set(ARCHIVE_CONF["allowed_root_files"])
PACKAGE_INSTRUCTIONS_HEADING = str(ARCHIVE_CONF["package_instructions_heading"])


def development_only(path: str) -> bool:
    if path in DEVELOPMENT_FILES:
        return True
    return any(path == d or path.startswith(d + "/") for d in DEVELOPMENT_DIRECTORIES)


def source_files(revision: str) -> list[str]:
    listed = subprocess.check_output(["git", "ls-tree", "-r", "-z", "--name-only", revision], cwd=ROOT)
    return [os.fsdecode(path) for path in listed.split(b"\0") if path]


def _as_list(value) -> list[str]:
    if value is None:
        return []
    return [value] if isinstance(value, str) else list(value)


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
    """Relative file links from inline Markdown and reference definitions (zero regex)."""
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
            if name in ALLOWED_ROOT_FILES or (len(parts) > 1 and parts[0] in PACKAGE_DIRECTORIES):
                continue
            raise RuntimeError(f"Unexpected file exported in package archive: {name}")

        def exported_file(name: str) -> bool:
            return name in paths and paths[name].isfile()

        def exported_directory(name: str) -> bool:
            prefix = name.rstrip("/") + "/"
            return any(path.startswith(prefix) and entry.isfile() for path, entry in paths.items())

        tracked = source_files(revision)
        package_prefixes = tuple(f"{d}/" for d in PACKAGE_DIRECTORIES)
        package_files = [name for name in tracked if name.startswith(package_prefixes)]
        for required in (*REQUIRED_FILES, *package_files):
            if not exported_file(required):
                raise RuntimeError(f"Required file missing from the archive: {required}")

        for document in ENTRY_DOCUMENTS:
            content = package.extractfile(paths[document])
            assert content is not None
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
        executables = _as_list(manifest.get("bin"))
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
            for path in _as_list(namespace_path):
                if not exported_directory(path):
                    raise RuntimeError(f"Autoload directory missing from the archive: {path}")
        mate = manifest.get("extra", {}).get("ai-mate")
        if not isinstance(mate, dict):
            raise RuntimeError("The Composer package declares no Mate extension (extra.ai-mate)")
        for key in ("scan-dirs", "includes", "instructions", "skills"):
            declared = _as_list(mate.get(key))
            if not declared:
                raise RuntimeError(f"The Mate extension declares no {key}")
            for path in declared:
                if not (exported_file(path) or exported_directory(path)):
                    raise RuntimeError(f"Mate extension path ({key}) missing from the archive: {path}")

    return sum(entry.isfile() for entry in paths.values())


def export_archive(revision: str, destination: Path) -> Path:
    execute("archive.export", ["git", "archive", "--format=tar", f"--output={destination}", revision], ROOT)
    return destination


def versioned_archive(source: Path, destination: Path, version: str) -> str:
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


def archive_repository(archive: Path, *, version: str | None = None) -> dict:
    with tarfile.open(archive, mode="r:") as package:
        exported = package.extractfile("composer.json")
        if exported is None:
            raise RuntimeError("Archive Composer metadata cannot be read")
        dependency = json.load(exported)
    if version is not None:
        dependency["version"] = version
    dependency["dist"] = {
        "type": "tar",
        "url": archive.as_uri(),
        "shasum": hashlib.sha1(archive.read_bytes(), usedforsecurity=False).hexdigest(),
    }
    return {"type": "package", "package": dependency}


def published_commit(version: str) -> str | None:
    ref = f"refs/tags/{version}"
    local = subprocess.run(
        ["git", "rev-parse", "--verify", "--quiet", ref + "^{commit}"],
        cwd=ROOT, text=True, stdout=subprocess.PIPE, check=False,
    )
    if local.returncode == 0:
        return local.stdout.strip()
    lookup = subprocess.run(
        ["git", "ls-remote", "--tags", UPSTREAM, ref, ref + "^{}"],
        cwd=ROOT, text=True, stdout=subprocess.PIPE, check=False,
    )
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
        if not is_release_number(candidate):
            continue
        rest = line[close + 1:]
        if rest == "" or (rest.startswith(" - ") and is_iso_date(rest[3:])):
            return candidate
    return None


def release_target(changelog: str, revision: str, requested: str | None) -> str:
    declared = _first_changelog_release(changelog)
    if requested is not None:
        if requested != "dev-candidate" and not is_release_number(requested):
            raise RuntimeError("--target-version must be a release number X.Y.Z or dev-candidate")
        return requested
    if declared is None:
        return "dev-candidate"
    released = published_commit(declared)
    return declared if released is None or released == revision else "dev-candidate"
