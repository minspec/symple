#!/usr/bin/env python3
"""Audit registry packages and direct archives in uv.lock against OSV PyPI advisories."""

from __future__ import annotations

import argparse
import json
from pathlib import Path
import sys
import tomllib
import urllib.error
import urllib.parse
import urllib.request


OSV_BATCH_URL = "https://api.osv.dev/v1/querybatch"
BATCH_SIZE = 100


def is_pypi_registry(registry: str) -> bool:
    host = urllib.parse.urlparse(registry).hostname
    return host == "pypi.org" or (host is not None and host.endswith(".pypi.org"))


def parse_pypi_packages(lock_path: Path) -> list[tuple[str, str]]:
    data = tomllib.loads(lock_path.read_text(encoding="utf-8"))
    packages: list[tuple[str, str]] = []
    seen: set[tuple[str, str]] = set()
    for entry in data.get("package", []):
        source = entry.get("source")
        if not isinstance(source, dict):
            continue
        registry = str(source.get("registry", ""))
        if not is_pypi_registry(registry) and not source.get("url"):
            continue
        name = str(entry["name"])
        version = str(entry["version"])
        key = (name, version)
        if key not in seen:
            seen.add(key)
            packages.append(key)
    return packages


def query_osv(packages: list[tuple[str, str]]) -> list[tuple[str, str, list[str]]]:
    findings: list[tuple[str, str, list[str]]] = []
    for start in range(0, len(packages), BATCH_SIZE):
        chunk = packages[start : start + BATCH_SIZE]
        payload = {
            "queries": [
                {"package": {"name": name, "ecosystem": "PyPI"}, "version": version}
                for name, version in chunk
            ]
        }
        request = urllib.request.Request(
            OSV_BATCH_URL,
            data=json.dumps(payload).encode("utf-8"),
            headers={
                "Content-Type": "application/json",
                "Accept": "application/json",
                "User-Agent": "minspec-symple-uv-audit",
            },
        )
        with urllib.request.urlopen(request, timeout=30) as response:
            body = json.loads(response.read().decode("utf-8"))
        results = body.get("results", [])
        if len(results) != len(chunk):
            raise RuntimeError(f"OSV batch response length mismatch ({len(results)} != {len(chunk)})")
        for (name, version), item in zip(chunk, results, strict=True):
            vulns = [str(v["id"]) for v in item.get("vulns", []) if isinstance(v, dict) and "id" in v]
            if vulns:
                findings.append((name, version, vulns))
    return findings


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "lockfile",
        type=Path,
        default=Path("resources/mago/serena/uv.lock"),
        nargs="?",
        help="Path to uv.lock file to audit",
    )
    args = parser.parse_args(argv)

    if not args.lockfile.is_file():
        print(f"uv.lock not found: {args.lockfile}", file=sys.stderr)
        return 2

    packages = parse_pypi_packages(args.lockfile)
    if not packages:
        print(f"No PyPI packages or direct archives found in {args.lockfile}", file=sys.stderr)
        return 2

    try:
        findings = query_osv(packages)
    except (OSError, urllib.error.URLError, ValueError, RuntimeError) as error:
        print(f"OSV audit request failed: {error}", file=sys.stderr)
        return 2

    if findings:
        total = sum(len(ids) for _, _, ids in findings)
        print(f"Found {total} advisory(ies) across {len(findings)} package(s) in {args.lockfile}:", file=sys.stderr)
        for name, version, ids in findings:
            print(f"  - {name}=={version}: {', '.join(ids)}", file=sys.stderr)
        return 1

    print(f"uv.lock audit passed: {len(packages)} packages checked against PyPI advisories, 0 known advisories.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
