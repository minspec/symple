#!/usr/bin/env python3
"""Develop minspec/symple in its own Symfony consumer (native PHP or the checkout's FrankenPHP image)."""
from __future__ import annotations

import argparse
import hashlib
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import sys
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
DEV = Path(__file__).resolve().parent
if str(DEV) not in sys.path:
    sys.path.insert(0, str(DEV))

from conf_graph import load_config_graph  # noqa: E402

_RUNTIME_CONF = load_config_graph(ROOT).data("conf.harness.runtime")
_PATHS = _RUNTIME_CONF["paths"]
_NETWORK = _RUNTIME_CONF["network"]
_TIMEOUTS = _RUNTIME_CONF["timeouts"]
APP = ROOT / _PATHS["app"]


def workspace_identity(root: Path) -> tuple[str, int]:
    identity = hashlib.sha256(str(root.resolve()).encode()).hexdigest()
    return "symple-" + identity[:12], int(_NETWORK["port_base"]) + int(identity[:8], 16) % int(_NETWORK["port_span"])


def environment(native: bool = False) -> dict[str, str]:
    env = dict(os.environ)
    _, port = workspace_identity(ROOT)
    selected_port = env.get("SYMPLE_HTTP_PORT", str(port))
    port_min = int(_NETWORK["port_min"])
    port_max = int(_NETWORK["port_max"])
    if not selected_port.isdigit() or not port_min <= int(selected_port) <= port_max:
        raise ValueError(f"SYMPLE_HTTP_PORT must be a port between {port_min} and {port_max}")
    env.update({
        "SYMPLE_NATIVE": "1" if native else "0",
        "SYMPLE_HTTP_PORT": selected_port,
        "SYMPLE_UID": str(os.getuid()),
        "SYMPLE_GID": str(os.getgid()),
    })
    if not native:
        dockerfile_rel = Path(_PATHS["php_dockerfile"]).relative_to("dev")
        recipe = (DEV / dockerfile_rel).read_bytes()
        image_hash = hashlib.sha256(recipe).hexdigest()[:16]
        env["SYMPLE_PHP_IMAGE"] = f"symple-php:{image_hash}-{os.getuid()}-{os.getgid()}"
    return env


def run(argv: list[str], *, cwd: Path = ROOT, env: dict | None = None,
        capture: bool = False) -> subprocess.CompletedProcess:
    return subprocess.run(argv, cwd=cwd, env=env, check=True, text=True,
                          stdout=subprocess.PIPE if capture else None)


def require_docker() -> None:
    if not shutil.which("docker"):
        raise ValueError("Docker is unavailable; use --native with PHP >=8.6.1 and Composer ^2.11.4, or provide a working Docker engine")
    run(["docker", "info", "--format", "{{.ServerVersion}}"], capture=True)
    run(["docker", "compose", "version", "--short"], capture=True)


def prepare_image(env: dict[str, str]) -> None:
    require_docker()
    compose(["build", "php"], env)


def compose(arguments: list[str], env: dict[str, str], *, capture: bool = False):
    project, _ = workspace_identity(ROOT)
    compose_rel = Path(_PATHS["compose_file"]).relative_to("dev")
    return run(["docker", "compose", "--project-directory", str(DEV),
                "--project-name", project, "--file", str(DEV / compose_rel),
                *arguments], env=env, capture=capture)


def check_running_image(env: dict[str, str]) -> None:
    require_docker()
    ids = compose(["ps", "--status", "running", "--quiet", "php"], env, capture=True).stdout.split()
    if not ids:
        raise ValueError("The development application is not running; run dev/run.py up")
    image = env["SYMPLE_PHP_IMAGE"]
    try:
        expected = run(["docker", "image", "inspect", "--format", "{{.Id}}", image], env=env, capture=True).stdout.strip()
    except subprocess.CalledProcessError as error:
        raise ValueError("The selected development image is unavailable; run dev/run.py up") from error
    actual = run(["docker", "inspect", "--format", "{{.Image}}", *ids], env=env, capture=True).stdout.split()
    if actual != [expected] * len(ids):
        raise ValueError("The running application uses a different build; run dev/run.py up")


def native_command(argv: list[str]) -> list[str]:
    if not argv:
        raise ValueError("exec requires a command after the subcommand")
    php = os.environ.get("PHP_BIN", "php")
    if argv[0] == "php":
        return [php, *argv[1:]]
    if argv[0] == "composer":
        composer = os.environ.get("COMPOSER_BIN", "composer")
        return ([php, composer] if composer.endswith(".phar") else [composer]) + argv[1:]
    if argv[0] in {"bin/console", "vendor/bin/mate"}:
        return [php, *argv]
    return argv


def execute(argv: list[str], env: dict[str, str], native: bool, *, cwd: Path = APP, running: bool = True):
    if native:
        return run(native_command(argv), cwd=cwd, env=env)
    relative = cwd.relative_to(ROOT)
    directory = str(Path("/workspace") / relative)
    if running:
        return compose(["exec", "--no-TTY", "--workdir", directory, "php", *argv], env)
    return compose(["run", "--rm", "--no-deps", "--workdir", directory, "php", *argv], env)


def ensure_secret() -> None:
    destination = APP / ".env.local"
    if not destination.exists():
        descriptor = os.open(destination, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(descriptor, "w") as output:
            output.write("APP_SECRET=" + secrets.token_hex(32) + "\n")


def prepare(env: dict[str, str], native: bool) -> None:
    if not native:
        prepare_image(env)
    ensure_secret()
    common = ["install", "--prefer-dist", "--no-interaction", "--no-progress"]
    execute(["composer", *common], env, native, cwd=ROOT, running=False)
    execute(["composer", *common], env, native, running=False)
    execute(["php", "vendor/bin/mate", "discover", "--composer", "--no-interaction"], env, native, running=False)
    execute(["php", "bin/console", "cache:clear", "--no-interaction"], env, native, running=False)


def readiness(env: dict[str, str]) -> None:
    host = str(_NETWORK["host"])
    health_path = str(_NETWORK["health_path"])
    health_body = str(_NETWORK["health_body"]).encode()
    url = f"http://{host}:" + env["SYMPLE_HTTP_PORT"] + health_path
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    with opener.open(url, timeout=int(_TIMEOUTS["readiness_seconds"])) as response:
        if response.status != 200 or response.read(256) != health_body:
            raise ValueError("The development application's health response is not valid")
    print(json.dumps({"status": "ready", "application": str(APP), "url": url.removesuffix(health_path)}))


def sync_composer_cache(direction: str, cache_dir: Path, env: dict[str, str]) -> None:
    """Copy Composer cache between a host directory and the compose cache volume."""
    cache_dir.mkdir(parents=True, exist_ok=True)
    if direction == "seed":
        if not any(cache_dir.iterdir()):
            return
        prepare_image(env)
        compose([
            "run", "--rm", "--no-deps",
            "--volume", f"{cache_dir.resolve()}:/host-composer-cache:ro",
            "php", "sh", "-ec",
            "mkdir -p /home/dev/.cache/composer && cp -a --no-preserve=ownership /host-composer-cache/. /home/dev/.cache/composer/",
        ], env)
    else:
        compose([
            "run", "--rm", "--no-deps",
            "--volume", f"{cache_dir.resolve()}:/host-composer-cache",
            "php", "sh", "-ec",
            "if [ -d /home/dev/.cache/composer ]; then cp -a --no-preserve=ownership /home/dev/.cache/composer/. /host-composer-cache/; fi",
        ], env)


def main(arguments=None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--native", action="store_true", help="Use host PHP and Composer")
    commands = parser.add_subparsers(dest="command", required=True)
    for name, help_text in [
        ("prepare", "Install locked dependencies and initialize the consuming application"),
        ("up", "Prepare and serve through the pinned FrankenPHP image"),
        ("serve", "Serve with native PHP in the foreground"),
        ("status", "Inspect running application readiness without starting it"),
        ("check", "Check the Symfony container, Twig and Mate discovery"),
        ("down", "Stop this worktree's Docker stack; retain dependency caches"),
    ]:
        commands.add_parser(name, help=help_text)
    for name, help_text in [
        ("seed-cache", "Copy host Composer cache into the Docker compose cache volume"),
        ("export-cache", "Copy the Docker compose Composer cache volume back to a host directory"),
    ]:
        sub = commands.add_parser(name, help=help_text)
        sub.add_argument("cache_dir", type=Path)
    execute_parser = commands.add_parser("exec", help="Run a command in the consuming application")
    execute_parser.add_argument("arguments", nargs=argparse.REMAINDER)
    args = parser.parse_args(arguments)
    env = environment(args.native)

    if args.command == "prepare":
        prepare(env, args.native)
    elif args.command == "up":
        if args.native:
            raise ValueError("Use --native prepare followed by --native serve; native serving runs in the foreground")
        prepare(env, False)
        compose(["up", "--detach", "--wait", "--wait-timeout", str(int(_TIMEOUTS["compose_wait_seconds"]))], env)
        check_running_image(env)
        readiness(env)
    elif args.command == "serve":
        if not args.native:
            raise ValueError("serve is the native foreground command; use up for FrankenPHP")
        run(native_command(["php", "-S", f"{_NETWORK['host']}:" + env["SYMPLE_HTTP_PORT"],
                            "-t", "public", "public/index.php"]), cwd=APP, env=env)
    elif args.command == "status":
        if not args.native:
            require_docker()
            compose(["ps"], env)
        readiness(env)
    elif args.command == "down":
        if args.native:
            raise ValueError("Stop the foreground native server with Ctrl-C")
        require_docker()
        compose(["down"], env)
    elif args.command in {"seed-cache", "export-cache"}:
        sync_composer_cache("seed" if args.command == "seed-cache" else "export", args.cache_dir, env)
    elif args.command in {"exec", "check"}:
        if not args.native:
            check_running_image(env)
        if args.command == "exec":
            execute(args.arguments, env, args.native)
        else:
            for command in [
                ["php", "bin/console", "lint:container", "--no-interaction"],
                ["php", "bin/console", "lint:twig", "templates", "--no-interaction"],
                ["php", "bin/console", "debug:container", "App\\Controller\\DevelopmentController", "--no-interaction"],
                ["php", "vendor/bin/mate", "tools:list", "--format=json"],
                ["php", "vendor/bin/mate", "tools:call", "symfony-service-detail", "--id=App\\Controller\\DevelopmentController", "--format=json"],
            ]:
                execute(command, env, args.native)
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except (ValueError, OSError, subprocess.CalledProcessError, urllib.error.URLError) as error:
        print("symple development: " + str(error), file=sys.stderr)
        raise SystemExit(error.returncode if isinstance(error, subprocess.CalledProcessError) else 1)
