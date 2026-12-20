"""Launch the selected application's Serena session with private, reusable state."""
import argparse
import fcntl
import json
import os
from pathlib import Path
import re
import sys

try:
    import symple_php_domain.freshness as freshness
    import symple_serena_backend
except ModuleNotFoundError:
    _PROVIDER_DIR = Path(__file__).resolve().parent
    for _candidate in (_PROVIDER_DIR / "domain" / "src", _PROVIDER_DIR / "backend" / "src"):
        if _candidate.is_dir() and str(_candidate) not in sys.path:
            sys.path.insert(0, str(_candidate))
    import symple_php_domain.freshness as freshness
    import symple_serena_backend


PROJECT = Path("/app")
STATE = Path("/state")
PHP_BINARY = freshness.PHP_BINARY
PREPARATION_VERIFIER = Path(__file__).resolve().with_name("verify-preparation.php")
TRUST_REQUIRED = freshness.TRUST_REQUIRED
BACKEND_KEY = symple_serena_backend.BACKEND_KEY
LANGUAGE_SERVER_KEY = symple_serena_backend.COMPOSITE_SERVER_KEY
INCLUDED_APIS = [
    "lsp.restart_language_server",
    "lsp.get_diagnostics_for_file",
    "lsp.get_diagnostics_for_symbol",
    "lsp.get_symbol_references",
    "symfony.get_file_diagnostics",
    "symfony.check_status",
    "edit.delete_lines",
    "edit.insert_at_line",
    "edit.replace_lines",
]


def require_project_trust(trust_project_code):
    freshness.require_project_trust(trust_project_code)


def preparation_generation(project=PROJECT, *, trust_project_code=False):
    """Verify prepared artifacts using provider-owned code without loading application PHP."""
    return freshness.preparation_generation(
        project,
        trust_project_code=trust_project_code,
        php_binary=PHP_BINARY,
        verifier=PREPARATION_VERIFIER,
    )


def write_json(path, value):
    temporary = path.with_name(path.name + ".tmp")
    temporary.write_text(json.dumps(value, indent=2) + "\n")
    temporary.replace(path)


def configured_state_dir(project=PROJECT):
    composer = project / "composer.json"
    try:
        if composer.is_symlink() or not composer.is_file() or composer.stat().st_size > 1_048_576:
            return ".symple"
        raw = json.loads(composer.read_text(encoding="utf-8"))["extra"]["symple"]["state-dir"]
    except (OSError, UnicodeError, json.JSONDecodeError, KeyError, TypeError):
        return ".symple"
    if not isinstance(raw, str):
        return ".symple"
    normalized = re.sub(r"^(?:\./)+", "", raw.replace("\\", "/")).rstrip("/")
    if not normalized or normalized.startswith("/") or re.search(r"[\x00-\x1f\x7f:]", normalized) or {"", ".", ".."} & set(normalized.split("/")):
        return ".symple"
    return normalized


def main():
    parser = argparse.ArgumentParser(description=__doc__, allow_abbrev=False)
    parser.add_argument("--trust-project-code", action="store_true", help="Acknowledge execution of application code and configured extensions.")
    args = parser.parse_args()
    if not args.trust_project_code:
        parser.error(TRUST_REQUIRED)
    os.umask(0o077)
    home = Path(os.environ["SERENA_HOME"])
    project = STATE / "project"
    home.mkdir(parents=True, exist_ok=True)
    project.mkdir(parents=True, exist_ok=True)

    # The volume belongs to one canonical application, user and image. Keep its
    # generated configuration and index consistent across concurrent clients.
    with (STATE / "session.lock").open("a") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            print("Another Serena session is using this application's provider state. Close it before reconnecting.", file=sys.stderr)
            raise SystemExit(2) from None
        freshness.authorize_project_code(trust_project_code=args.trust_project_code)
        symple_serena_backend.verify_registered_backend()
        write_json(home / "serena_config.yml", {
            "projects": [],
            "trusted_project_path_patterns": [],
            "project_serena_folder_location": str(project),
            "web_dashboard": False,
            "web_dashboard_open_on_launch": False,
            "gui_log_window": False,
        })
        ignored_paths = list(dict.fromkeys([
            "var", ".serena", configured_state_dir(PROJECT), ".phpunit.cache", "public/assets",
        ]))
        write_json(project / "project.yml", {
            "project_name": "application",
            "language_backend": BACKEND_KEY,
            "language_servers": [LANGUAGE_SERVER_KEY],
            "read_only": False,
            "ignored_paths": ignored_paths,
            "included_apis": list(INCLUDED_APIS),
        })
        from serena.cli import top_level

        top_level(args=[
            "start-mcp-server", "--project", str(PROJECT), "--transport", "stdio",
            "--language-backend", BACKEND_KEY,
            "--agent-interface", "REPL", "--context", "desktop-app",
            "--mode", "editing", "--mode", "no-onboarding",
            "--enable-web-dashboard", "false", "--open-web-dashboard", "false",
            "--enable-gui-log-window", "false", "--log-level", "WARNING",
        ])


if __name__ == "__main__":
    main()
