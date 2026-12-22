#!/usr/bin/env python3
"""Unified local and CI verification, selection, inventory, and calibration CLI for minspec/symple."""
from __future__ import annotations

import argparse
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time
from typing import Any

ROOT = Path(__file__).resolve().parents[1]
DEV_DIR = ROOT / "dev"
if str(DEV_DIR) not in sys.path:
    sys.path.insert(0, str(DEV_DIR))


def _php() -> str:
    return os.environ.get("PHP_BIN", "php")


def _composer() -> list[str]:
    exe = os.environ.get("COMPOSER_BIN", "composer")
    return [_php(), exe] if exe.endswith(".phar") else [exe]


def _run_step(name: str, cmd: list[str], *, cwd: Path = ROOT, env: dict[str, str] | None = None) -> dict[str, Any]:
    start = time.monotonic()
    print(f"==> [{name}] {' '.join(cmd)}", flush=True)
    proc = subprocess.run(cmd, cwd=cwd, env=env)
    elapsed = round(time.monotonic() - start, 3)
    status = "passed" if proc.returncode == 0 else "failed"
    print(f"    [{name}] {status} ({elapsed:.2f}s)", flush=True)
    return {"step": name, "status": status, "exit_code": proc.returncode, "duration_s": elapsed}


def _git_files_with_suffix(suffix: str) -> list[str]:
    raw = subprocess.check_output(["git", "ls-files", "-z", "--cached", "--others", "--exclude-standard", "--", f"*{suffix}"], cwd=ROOT)
    seen: list[str] = []
    for p in raw.split(b"\x00"):
        rel = p.decode("utf-8", errors="replace")
        if rel and rel not in seen and (ROOT / rel).is_file():
            seen.append(rel)
    return seen


def _step_php_lint() -> dict[str, Any]:
    start = time.monotonic()
    files = _git_files_with_suffix(".php")
    print(f"==> [php-lint] php -l across {len(files)} tracked PHP files", flush=True)
    for rel in files:
        res = subprocess.run([_php(), "-l", rel], cwd=ROOT, capture_output=True, text=True)
        if res.returncode != 0:
            print(res.stdout + res.stderr, file=sys.stderr)
            return {"step": "php-lint", "status": "failed", "exit_code": res.returncode, "duration_s": round(time.monotonic() - start, 3), "failed_file": rel}
    elapsed = round(time.monotonic() - start, 3)
    print(f"    [php-lint] passed ({elapsed:.2f}s)", flush=True)
    return {"step": "php-lint", "status": "passed", "exit_code": 0, "duration_s": elapsed, "files": len(files)}


def _step_py_compile() -> dict[str, Any]:
    files = _git_files_with_suffix(".py")
    return _run_step("py-compile", [sys.executable, "-m", "py_compile", *files])


def _step_bash_syntax() -> dict[str, Any]:
    scripts = ["bin/symple-mago", "bin/symple-browser", "scripts/release-plan.sh", "resources/mago/serena/build.sh"]
    start = time.monotonic()
    print(f"==> [bash-syntax] bash -n {' '.join(scripts)}", flush=True)
    for rel in scripts:
        res = subprocess.run(["bash", "-n", rel], cwd=ROOT, capture_output=True, text=True)
        if res.returncode != 0:
            print(res.stdout + res.stderr, file=sys.stderr)
            return {"step": "bash-syntax", "status": "failed", "exit_code": res.returncode, "duration_s": round(time.monotonic() - start, 3), "failed_file": rel}
    elapsed = round(time.monotonic() - start, 3)
    print(f"    [bash-syntax] passed ({elapsed:.2f}s)", flush=True)
    return {"step": "bash-syntax", "status": "passed", "exit_code": 0, "duration_s": elapsed}


def cmd_fast(args: argparse.Namespace) -> int:
    report: list[dict[str, Any]] = []
    failed = False

    def record(res: dict[str, Any]) -> bool:
        nonlocal failed
        report.append(res)
        if res["status"] == "failed":
            failed = True
            return False
        return True

    steps = [
        _step_php_lint,
        _step_py_compile,
        _step_bash_syntax,
        lambda: _run_step("composer-validate", [sys.executable, "tools/validate-composer.py"]),
        lambda: _run_step("docs-check", [*_composer(), "run", "docs:check"]),
        lambda: _run_step("conf-graph", [sys.executable, "dev/conf_graph.py", "--validate"]),
        lambda: _run_step("dependency-pins", [sys.executable, "tools/sync-deps.py", "--check"]),
        lambda: _run_step("bloat-check", [sys.executable, "dev/testkit/bloat.py"]),
        lambda: _run_step("archive-check", [sys.executable, "tools/check-package.py"]),
        lambda: _run_step("attribution-check", [sys.executable, "scripts/check_attribution.py", "--audit", "--head", "HEAD"]),
        lambda: _run_step("phpunit", [_php(), "vendor/bin/phpunit"]),
        lambda: _run_step("python-repo-tests", [sys.executable, "-m", "unittest", "discover", "-s", "tests", "-p", "test_*.py"]),
        lambda: _run_step("python-dev-tests", [sys.executable, "-m", "unittest", "discover", "-s", "dev/tests", "-p", "test_*.py"]),
    ]

    for fn in steps:
        if not record(fn()) and args.fail_fast:
            break

    # Website PHPUnit (optional locally if website/vendor is absent unless --strict-tools).
    if not (failed and args.fail_fast):
        if (ROOT / "website/vendor/bin/phpunit").is_file():
            record(_run_step("website-phpunit", [_php(), "website/vendor/bin/phpunit", "-c", "website/phpunit.xml.dist"]))
        elif args.strict_tools:
            record({"step": "website-phpunit", "status": "failed", "exit_code": 1, "duration_s": 0.0, "reason": "website/vendor missing"})
        else:
            print("==> [website-phpunit] skipped (website/vendor not installed)", flush=True)
            report.append({"step": "website-phpunit", "status": "skipped", "exit_code": 0, "duration_s": 0.0})

    # Optional external linters (shellcheck, actionlint).
    if not (failed and args.fail_fast):
        for tool_name, cmd in (
            ("shellcheck", ["shellcheck", "-S", "warning", "bin/symple-mago", "bin/symple-browser", "scripts/release-plan.sh", "resources/mago/serena/build.sh"]),
            ("actionlint", ["actionlint"]),
        ):
            if shutil.which(tool_name):
                if not record(_run_step(tool_name, cmd)) and args.fail_fast:
                    break
            elif args.strict_tools:
                record({"step": tool_name, "status": "failed", "exit_code": 1, "duration_s": 0.0, "reason": f"{tool_name} not installed"})
                if args.fail_fast:
                    break
            else:
                print(f"==> [{tool_name}] skipped (not installed)", flush=True)
                report.append({"step": tool_name, "status": "skipped", "exit_code": 0, "duration_s": 0.0})

    if args.json_report:
        args.json_report.parent.mkdir(parents=True, exist_ok=True)
        args.json_report.write_text(json.dumps({"ok": not failed, "steps": report}, indent=2) + "\n", encoding="utf-8")

    return 1 if failed else 0


def cmd_lowest(args: argparse.Namespace) -> int:
    if args.isolated:
        temp_dir = Path(tempfile.mkdtemp(prefix="symple-lowest-"))
        try:
            work = temp_dir / "repo"
            shutil.copytree(ROOT, work, ignore=shutil.ignore_patterns("vendor", ".git", "__pycache__", ".phpunit.cache", "node_modules", "var", "out"), symlinks=True)
            r1 = _run_step("composer-lowest", [*_composer(), "update", "--prefer-lowest", "--prefer-dist", "--no-interaction", "--no-progress"], cwd=work)
            if r1["exit_code"] != 0:
                return r1["exit_code"]
            r2 = _run_step("phpunit-lowest", [_php(), "vendor/bin/phpunit"], cwd=work)
            return r2["exit_code"]
        finally:
            shutil.rmtree(temp_dir, ignore_errors=True)
    r1 = _run_step("composer-lowest", [*_composer(), "update", "--prefer-lowest", "--prefer-dist", "--no-interaction", "--no-progress"])
    if r1["exit_code"] != 0:
        return r1["exit_code"]
    return _run_step("phpunit-lowest", [_php(), "vendor/bin/phpunit"])["exit_code"]


def cmd_audit(args: argparse.Namespace) -> int:
    targets = [
        ("root", ROOT, ["composer.json", "composer.lock"]),
        ("dev/app", ROOT / "dev/app", ["dev/app/composer.json", "dev/app/composer.lock"]),
        ("website", ROOT / "website", ["website/composer.json", "website/composer.lock"]),
    ]
    changed: set[str] | None = None
    if args.changed_only and args.base and args.head:
        raw = subprocess.check_output(["git", "diff", "--name-only", "-z", f"{args.base}...{args.head}", "--"], cwd=ROOT)
        changed = {p.decode("utf-8", errors="replace") for p in raw.split(b"\x00") if p}

    rc = 0
    for label, directory, watch_files in targets:
        if changed is not None and not (set(watch_files) & changed):
            print(f"==> [audit:{label}] skipped (unchanged)", flush=True)
            continue
        res = _run_step(f"audit:{label}", [*_composer(), "audit", "--locked", "--no-interaction"], cwd=directory)
        if res["exit_code"] != 0:
            rc = res["exit_code"]

    if changed is None or "resources/mago/serena/uv.lock" in changed:
        res = _run_step("audit:serena-uv", [sys.executable, "tools/audit-uv-lock.py", "resources/mago/serena/uv.lock"])
        if res["exit_code"] != 0:
            rc = res["exit_code"]
    else:
        print("==> [audit:serena-uv] skipped (unchanged)", flush=True)
    return rc


def cmd_consumer(args: argparse.Namespace) -> int:
    if args.tmux:
        start_cmd = [sys.executable, "dev/lifecycle-tmux.py", "start", "--story", "lifecycle", "--timeout", str(args.timeout)]
        if args.target_version:
            start_cmd.extend(["--target-version", args.target_version])
        run_dir = subprocess.check_output(start_cmd, cwd=ROOT, text=True).strip()
        return subprocess.run([sys.executable, "dev/lifecycle-tmux.py", "watch", run_dir], cwd=ROOT).returncode
    cmd = [sys.executable, "tools/check-package.py", "--consumer", "--scenario", args.scenario]
    if args.revision:
        cmd.extend(["--revision", args.revision])
    if args.target_version:
        cmd.extend(["--target-version", args.target_version])
    return subprocess.run(cmd, cwd=ROOT).returncode


def cmd_providers(args: argparse.Namespace) -> int:
    cmd = [sys.executable, "tools/check-package.py", "--providers-only"]
    if args.revision:
        cmd.extend(["--revision", args.revision])
    if args.target_version:
        cmd.extend(["--target-version", args.target_version])
    return subprocess.run(cmd, cwd=ROOT).returncode


def cmd_browser(args: argparse.Namespace) -> int:
    cmd = [sys.executable, "dev/check-headless.py", str(args.app)]
    if args.docker:
        cmd.append("--docker")
    return subprocess.run(cmd, cwd=ROOT).returncode


def cmd_buildx_prewarm(args: argparse.Namespace) -> int:
    """Build and load a local Docker image with GitHub Actions BuildKit cache."""
    if args.target == "dev-php":
        dockerfile = ROOT / "dev/images/php/Dockerfile"
        tag_hash = hashlib.sha256(dockerfile.read_bytes()).hexdigest()[:16]
        tag = f"symple-php:{tag_hash}-{os.getuid()}-{os.getgid()}"
        cmd = [
            "docker", "buildx", "build", "--load",
            "--file", str(dockerfile),
            "--build-arg", f"UID={os.getuid()}", "--build-arg", f"GID={os.getgid()}",
            "--cache-from", "type=gha,scope=dev-php",
            "--cache-to", "type=gha,mode=max,scope=dev-php",
            "--tag", tag, str(ROOT / "dev/images/php"),
        ]
    elif args.target == "mago":
        dockerfile = ROOT / "resources/mago/Dockerfile"
        tag = args.tag or "symple-mago:ci"
        scope = f"mago-{args.platform.replace('/', '-')}" if args.platform else "mago"
        cmd = ["docker", "buildx", "build", "--load", "--file", str(dockerfile),
               "--cache-from", f"type=gha,scope={scope}", "--cache-to", f"type=gha,mode=max,scope={scope}",
               "--tag", tag, str(ROOT / "resources/mago")]
        if args.platform:
            cmd.extend(["--platform", args.platform])
    else:
        dockerfile = ROOT / "resources/browser/Dockerfile"
        tag = args.tag or "symple-browser:ci"
        cmd = [
            "docker", "buildx", "build", "--load",
            "--file", str(dockerfile),
            "--cache-from", "type=gha,scope=browser",
            "--cache-to", "type=gha,mode=max,scope=browser",
            "--tag", tag, str(ROOT / "resources/browser"),
        ]
    return _run_step(f"buildx:{args.target}", cmd)["exit_code"]


def main(argv: list[str] | None = None) -> int:
    argv = sys.argv[1:] if argv is None else argv
    if argv and argv[0] == "select":
        # Let the classifier parse its own options, including --help.
        extra = argv[1:]
        if extra and extra[0] == "--":
            extra = extra[1:]
        return subprocess.run([sys.executable, "tools/ci-changes.py", *extra], cwd=ROOT).returncode

    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="command", required=True)

    p_fast = sub.add_parser("fast", help="Run fast lint, docs, archive, attribution, PHPUnit, Python, and bloat checks")
    p_fast.add_argument("--strict-tools", action="store_true", help="Fail if optional linters (shellcheck/actionlint) or website/vendor are absent")
    p_fast.add_argument("--no-fail-fast", dest="fail_fast", action="store_false", default=True, help="Continue running remaining steps after a failure")
    p_fast.add_argument("--json-report", type=Path, default=None, help="Write structured per-step timing evidence to JSON")

    p_low = sub.add_parser("lowest", help="Verify PHPUnit against --prefer-lowest dependencies")
    p_low.add_argument("--isolated", action="store_true", help="Run in a disposable temp copy so local composer.lock stays untouched")

    p_aud = sub.add_parser("audit", help="Run Composer lock audits and Serena uv.lock OSV audit")
    p_aud.add_argument("--changed-only", action="store_true", help="Audit only lockfiles changed between --base and --head")
    p_aud.add_argument("--base", default="")
    p_aud.add_argument("--head", default="")

    p_con = sub.add_parser("consumer", help="Run exported Composer archive consumer acceptance scenarios")
    p_con.add_argument("--scenario", choices=["all", "core", "fresh", "paths", "flex", "mate-upgrade"], default="all")
    p_con.add_argument("--tmux", action="store_true", help="Run inside attachable local tmux session with live JSONL telemetry")
    p_con.add_argument("--timeout", type=int, default=900)
    p_con.add_argument("--revision", default=None)
    p_con.add_argument("--target-version", default=None)

    p_prov = sub.add_parser("providers", help="Run Docker Mago + Serena provider checks against an installed consumer")
    p_prov.add_argument("--revision", default=None)
    p_prov.add_argument("--target-version", default=None)

    p_br = sub.add_parser("browser", help="Run headless Chromium feedback checks")
    p_br.add_argument("app", type=Path, nargs="?", default=ROOT / "dev/app")
    p_br.add_argument("--docker", action="store_true")

    sub.add_parser("select", help="Run fail-closed CI path classifier")

    p_inv = sub.add_parser("inventory", help="Emit automated AST and CI workflow inventory")
    p_inv.add_argument("--markdown", action="store_true")

    p_bloat = sub.add_parser("bloat-check", help="Run ongoing AST and CI bloat/zero-regex policy check")
    p_bloat.add_argument("--json", action="store_true")

    p_cal = sub.add_parser("calibrate", help="Run planted-defect mutation and negative-control calibration")
    p_cal.add_argument("--repo", type=Path, default=ROOT)
    p_cal.add_argument("--vendor", type=Path, default=None)
    p_cal.add_argument("--json-out", type=Path, default=None)

    p_bx = sub.add_parser("buildx-prewarm", help="Build and cache a Docker image with GitHub Actions BuildKit cache")
    p_bx.add_argument("--target", choices=["dev-php", "mago", "browser"], required=True)
    p_bx.add_argument("--tag", default=None)
    p_bx.add_argument("--platform", default=None)

    args = parser.parse_args(argv)
    if args.command == "fast":
        return cmd_fast(args)
    if args.command == "lowest":
        return cmd_lowest(args)
    if args.command == "audit":
        return cmd_audit(args)
    if args.command == "consumer":
        return cmd_consumer(args)
    if args.command == "providers":
        return cmd_providers(args)
    if args.command == "browser":
        return cmd_browser(args)
    if args.command == "inventory":
        extra = ["--markdown"] if args.markdown else []
        return subprocess.run([sys.executable, "dev/testkit/inventory.py", *extra], cwd=ROOT).returncode
    if args.command == "bloat-check":
        extra = ["--json"] if args.json else []
        return subprocess.run([sys.executable, "dev/testkit/bloat.py", *extra], cwd=ROOT).returncode
    if args.command == "calibrate":
        cmd = [sys.executable, "dev/testkit/calibrate.py", "--repo", str(args.repo)]
        if args.vendor:
            cmd.extend(["--vendor", str(args.vendor)])
        if args.json_out:
            cmd.extend(["--json-out", str(args.json_out)])
        return subprocess.run(cmd, cwd=ROOT).returncode
    if args.command == "buildx-prewarm":
        return cmd_buildx_prewarm(args)
    return 1


if __name__ == "__main__":
    raise SystemExit(main())
