#!/usr/bin/env python3
"""Verify the exported Composer archive of minspec/symple and optional Symfony consumers."""
from __future__ import annotations

import argparse
from pathlib import Path
import shutil
import subprocess
import sys
import tarfile
import tempfile

ROOT = Path(__file__).resolve().parents[1]
if str(ROOT / "dev") not in sys.path:
    sys.path.insert(0, str(ROOT / "dev"))

from harness.archive import (  # noqa: E402
    archive_repository,
    check_archive,
    entry_document_links,
    export_archive,
    release_target,
)
from harness.consumer import (  # noqa: E402
    SCENARIOS,
    run_core_scenario,
    run_flex_scenario,
    run_fresh_scenario,
    run_mate_upgrade_scenario,
    run_paths_scenario,
    run_providers_only_scenario,
)
from harness.runtime import PACKAGE_NAME, discard, execute, is_commit_sha  # noqa: E402

__all__ = ["check_archive", "entry_document_links", "release_target"]


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--consumer", action="store_true", help="Run independent Symfony consumer acceptance scenarios")
    parser.add_argument("--scenario", choices=["all", *SCENARIOS], default="all", help="Select a single consumer scenario (requires --consumer)")
    parser.add_argument("--providers", action="store_true", help="Include Docker Mago/Serena provider checks inside core consumer (requires --consumer)")
    parser.add_argument("--providers-only", action="store_true", help="Run a single clean consumer install dedicated to Docker Mago/Serena providers")
    parser.add_argument("--print-target", action="store_true", help="Print resolved candidate Composer version")
    parser.add_argument("--target-version", metavar="VERSION", help="Override target version (X.Y.Z or dev-candidate)")
    parser.add_argument("--revision", metavar="SHA", help="Archive this full 40- or 64-character Git commit SHA (defaults to HEAD)")
    args = parser.parse_args(argv)

    if args.providers and not args.consumer:
        parser.error("--providers requires --consumer")
    if args.scenario != "all" and not args.consumer:
        parser.error("--scenario requires --consumer")
    if args.providers_only and (args.consumer or args.providers):
        parser.error("--providers-only cannot be combined with --consumer or --providers")
    if args.target_version is not None and not (args.consumer or args.providers_only or args.print_target):
        parser.error("--target-version requires --consumer, --providers-only, or --print-target")
    if args.revision is not None and not is_commit_sha(args.revision):
        parser.error("--revision requires a full 40- or 64-character Git commit SHA")

    revision = execute("git.resolve-revision", ["git", "rev-parse", "--verify", (args.revision or "HEAD") + "^{commit}"], ROOT, capture=True).strip()
    target = "dev-candidate"
    if args.consumer or args.providers_only or args.print_target:
        changelog_res = subprocess.run(["git", "show", f"{revision}:CHANGELOG.md"], cwd=ROOT, capture_output=True, text=True)
        target = release_target(changelog_res.stdout if changelog_res.returncode == 0 else "", revision, args.target_version)
        if args.print_target:
            print(target)
            return 0
        print(f"Testing {PACKAGE_NAME} {target} from commit {revision}.", flush=True)

    temporary = Path(tempfile.mkdtemp(prefix="symple-package-"))
    try:
        archive = export_archive(revision, temporary / "symple.tar")
        count = check_archive(archive, revision)
        print(f"Repository archive verified for {PACKAGE_NAME}: {count} regular files; development files excluded.")
        if args.providers_only:
            run_providers_only_scenario(archive, temporary, revision, target)
            discard(temporary / "provider-consumer")
        elif args.consumer:
            selected = set(SCENARIOS) if args.scenario == "all" else {args.scenario}
            candidate = archive_repository(archive, version=target)
            if "core" in selected:
                run_core_scenario(archive, temporary, revision, providers=args.providers)
                discard(temporary / "consumer", temporary / "symple-0.0.0.tar", temporary / "symple-0.0.1.tar")
            if not args.providers:
                if "fresh" in selected:
                    run_fresh_scenario(temporary / "fresh", candidate, revision)
                    discard(temporary / "fresh")
                if "paths" in selected:
                    run_paths_scenario(temporary / "custom-paths", candidate)
                    discard(temporary / "custom-paths")
                if "flex" in selected:
                    run_flex_scenario(temporary / "flex-consumer", candidate)
                    discard(temporary / "flex-consumer", *temporary.glob("flex-consumer-*"))
            if "mate-upgrade" in selected:
                run_mate_upgrade_scenario(candidate, temporary / "mate-upgrade")
                discard(temporary / "mate-upgrade")
    except BaseException:
        print(f"Failed package check retained for inspection: {temporary}", file=sys.stderr)
        raise
    else:
        shutil.rmtree(temporary)
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except (OSError, RuntimeError, subprocess.CalledProcessError, tarfile.TarError) as error:
        print(f"Package check failed: {error}", file=sys.stderr)
        raise SystemExit(1)
