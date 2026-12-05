"""Exercise real Mate discovery and link ownership with nonstandard Composer directories."""
from collections.abc import Callable
import json
import os
from pathlib import Path

from environment_acceptance import run
from lifecycle_events import operation


VENDOR = "dependencies/php"
BIN = "tools/commands"
PACKAGE = "xormania/symfony-dev"
OPTIONS = ["--prefer-dist", "--no-interaction", "--no-progress"]


def detach(root: Path, php: str, *arguments: str) -> dict:
    result = run("symfony-dev.detach", [php, BIN + "/symfony-dev", "detach", *arguments, "--format=json"], root, allowed=(0, 2))
    document = json.loads(result.stdout)
    if document.get("operation") != "detach" or document.get("status") not in ("completed", "incomplete"):
        raise RuntimeError(f"Could not inspect the relocated app's detach result: {document}")
    return document


@operation("consumer.custom-composer-paths")
def check(parent: Path, candidate: dict, php: str, composer: list[str],
          operation_result: Callable, check_application: Callable) -> None:
    parent.mkdir()
    root = parent / "fresh"
    root.mkdir()
    config = {"vendor-dir": VENDOR, "bin-dir": BIN, "allow-plugins": {
        PACKAGE: True, "carthage-software/mago": True, "symfony/ai-mate-composer-plugin": True, "symfony/runtime": True}}
    # Verify default auto-setup: false creates no vendor link, state dir, or Mate files on relocated install.
    unopted = parent / "unopted"
    unopted.mkdir()
    unopted_manifest = {"name": "consumer/custom-paths-unopted", "type": "project", "config": config,
                        "repositories": [candidate], "minimum-stability": "beta", "prefer-stable": True}
    (unopted / "composer.json").write_text(json.dumps(unopted_manifest, indent=4) + "\n")
    (unopted / "AGENTS.md").write_text("# Consumer-owned installation notes\n")
    package = PACKAGE + ":" + candidate["package"]["version"]
    run("composer.require-unopted", [*composer, "require", "--dev", package, *OPTIONS], unopted, timeout=600)
    for forbidden in ("vendor", ".symfony-dev", "mate", "mago.toml"):
        if os.path.lexists(unopted / forbidden):
            raise RuntimeError(f"Default auto-setup: false unexpectedly created {forbidden} on relocated install")
    if (unopted / "AGENTS.md").read_text() != "# Consumer-owned installation notes\n":
        raise RuntimeError("Default auto-setup: false modified AGENTS.md on relocated install")

    # Now exercise opt-in auto-setup: true with relocated vendor-dir and bin-dir.
    manifest = {"name": "consumer/custom-paths", "type": "project", "config": config,
                "extra": {"symfony-dev": {"auto-setup": True}},
                "repositories": [candidate], "minimum-stability": "beta", "prefer-stable": True}
    (root / "composer.json").write_text(json.dumps(manifest, indent=4) + "\n")
    instructions = root / "AGENTS.md"
    owned_text = "# Consumer-owned installation notes\n"
    instructions.write_text(owned_text)
    run("composer.require", [*composer, "require", "--dev", package, *OPTIONS], root, timeout=600)
    alias = root / "vendor"
    if not alias.is_symlink() or not alias.samefile(root / VENDOR):
        raise RuntimeError("The relocated install did not create a project-local link to its Composer dependencies")
    mate = [php, BIN + "/symfony-dev", "mate"]
    check_application(root.resolve(), mate, VENDOR, BIN)
    if not (root / "mate/config.php").is_file() or not instructions.read_text().startswith(owned_text):
        raise RuntimeError("The relocated install did not initialize Mate or preserve the application's instructions")
    guide = (root / "mate/AGENT_INSTRUCTIONS.md").read_text()
    first_task = BIN + "/symfony-dev mate tools:call symfony_dev_project --format=json"
    if (BIN + "/symfony-dev mate" not in instructions.read_text() or BIN + "/symfony-dev mate tools:list" not in guide
            or "vendor/bin/mate tools:call symfony_dev_" in guide
            or first_task not in (root / ".symfony-dev/README.md").read_text()):
        raise RuntimeError("The installed instructions direct this application's first Mate task to the wrong executable")
    # Reuse the solved dependency graph in the remaining fresh installs. Only the local path state changes.
    solved = {name: (root / name).read_bytes() for name in ("composer.json", "composer.lock")}
    run("composer.install", [*composer, "install", *OPTIONS], root)
    check_application(root.resolve(), mate, VENDOR, BIN)
    # Users can move a checkout or discard an ignored link while its ownership record survives.
    alias.unlink()
    run("composer.install", [*composer, "install", *OPTIONS], root)
    if not alias.is_symlink() or not alias.samefile(root / VENDOR):
        raise RuntimeError("Reinstalling did not restore the missing, previously managed compatibility link")
    detach(root, php)
    if not alias.is_symlink() or not alias.samefile(root / VENDOR):
        raise RuntimeError("Previewing detach changed the compatibility link")
    sentinel = root / VENDOR / "consumer-owned.txt"
    sentinel.write_text("keep the dependency directory\n")
    applied = detach(root, php, "--apply")
    if (applied["status"] != "completed" or os.path.lexists(alias)
            or sentinel.read_text() != "keep the dependency directory\n"):
        raise RuntimeError("Applying detach did not remove only symfony-dev's compatibility link")
    detach(root, php, "--apply")

    def remove(app: Path) -> None:
        run("composer.remove", [*composer, "remove", "--dev", PACKAGE, "--no-interaction", "--no-progress"], app)

    def locked_application(name: str) -> Path:
        app = parent / name
        app.mkdir()
        for file, content in solved.items():
            (app / file).write_bytes(content)
        return app

    for collision in ("directory", "dangling", "foreign", "equivalent", "replacement", "same-target-replacement"):
        app = locked_application(collision)
        path = app / "vendor"
        outsider = app / "consumer-owned"
        outsider.mkdir()
        marker = outsider / "keep.txt"
        marker.write_bytes(b"application data")
        if collision == "directory":
            path.mkdir()
            marker = path / "keep.txt"
            marker.write_bytes(b"application data")
        elif collision == "dangling":
            path.symlink_to("does-not-exist")
        elif collision == "foreign":
            path.symlink_to("consumer-owned")
        elif collision == "equivalent":
            path.symlink_to(VENDOR)
        previous = path.lstat() if os.path.lexists(path) else None
        install = run("composer.install", [*composer, "install", *OPTIONS], app)
        if collision in ("replacement", "same-target-replacement"):
            if not path.is_symlink() or not path.samefile(app / VENDOR):
                raise RuntimeError("The replacement case must start with a link symfony-dev created")
            path.rename(app / "prior-compatibility-link")
            path.symlink_to("consumer-owned" if collision == "replacement" else VENDOR)
            previous = path.lstat()
        elif not os.path.samestat(previous, path.lstat()):
            raise RuntimeError(f"Installing symfony-dev replaced the application's {collision} vendor path")
        if collision == "equivalent":
            check_application(app.resolve(), mate, VENDOR, BIN)
        if collision in ("directory", "dangling", "foreign"):
            diagnostics = (install.stderr + install.stdout).lower().splitlines()
            if not any("mate" in line and "vendor" in line and "preserv" in line for line in diagnostics):
                raise RuntimeError(f"Composer did not explain the conflicting {collision} at vendor")
            cli = run("symfony-dev.inspect", [php, BIN + "/symfony-dev", "inspect", "--format=json"], app)
            if json.loads(cli.stdout).get("status") != "completed":
                raise RuntimeError("The vendor collision disabled symfony-dev tools that operate independently of Mate")
        if collision == "same-target-replacement":
            remove(app)
        else:
            detach(app, php, "--apply")
        if (not os.path.lexists(path) or not os.path.samestat(previous, path.lstat())
                or marker.read_bytes() != b"application data"):
            raise RuntimeError(f"symfony-dev changed or adopted the application's {collision} vendor path")

    check_occupied_commands(locked_application, php, composer, check_application)

    uninstall = locked_application("uninstall")
    run("composer.install", [*composer, "install", *OPTIONS], uninstall)
    if not (uninstall / "vendor").is_symlink():
        raise RuntimeError("Plain removal did not start with an owned compatibility link")
    remove(uninstall)
    if os.path.lexists(uninstall / "vendor"):
        raise RuntimeError("Removing the plugin left an owned compatibility link behind")
    production = locked_application("production")
    run("composer.install-no-dev", [*composer, "install", "--no-dev", *OPTIONS], production)
    if os.path.lexists(production / "vendor"):
        raise RuntimeError("A production install created a Mate compatibility link")


def check_occupied_commands(locked_application: Callable, php: str, composer: list[str], check_application: Callable) -> None:
    for name, vendor in (("symfony-dev-mate", VENDOR), ("mate", "vendor")):
        app = locked_application("occupied-" + name)
        manifest_file = app / "composer.json"
        manifest = json.loads(manifest_file.read_text())
        manifest["config"]["vendor-dir"] = vendor
        manifest_file.write_text(json.dumps(manifest, indent=4) + "\n")
        executable = app / BIN / name
        executable.parent.mkdir(parents=True)
        # Ordinary, non-executable application data. It must remain byte-for-byte intact.
        contents = "This file belongs to the existing application's tool directory."
        executable.write_text(contents)
        original = executable.lstat()
        install = run("composer.install", [*composer, "install", "--verbose", *OPTIONS], app)
        diagnostic = install.stdout + install.stderr
        if (contents in diagnostic or not os.path.samestat(original, executable.lstat())
                or executable.read_text() != contents):
            raise RuntimeError(f"Composer onboarding used or replaced the application's {name} file")
        if name == "mate" and not any("symfony-dev:" in line.lower() and "mate" in line.lower()
                                      and "symfony-dev mate" in line for line in diagnostic.splitlines()):
            raise RuntimeError(f"symfony-dev did not explain how to use Mate with an occupied {BIN}/{name}")
        check_application(app.resolve(), [php, BIN + "/symfony-dev", "mate"], vendor, BIN)
        cli = run("symfony-dev.inspect", [php, BIN + "/symfony-dev", "inspect", "--format=json"], app)
        if json.loads(cli.stdout).get("status") != "completed":
            raise RuntimeError(f"An occupied {name} command disabled independent symfony-dev CLI inspection")
        if name == "symfony-dev-mate":
            run("composer.remove", [*composer, "remove", "--dev", PACKAGE, "--no-interaction", "--no-progress"], app)
            if not executable.is_file() or executable.read_text() != contents:
                raise RuntimeError("Composer removal changed the application's original symfony-dev-mate file")
