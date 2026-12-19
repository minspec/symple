"""Launch the selected application's Serena session with private, reusable state."""
import argparse
import fcntl
import json
import os
from pathlib import Path
import sys

try:
    import symple_php_domain.container as container_domain
    import symple_php_domain.freshness as freshness
    import symple_serena_backend
except ModuleNotFoundError:
    _PROVIDER_DIR = Path(__file__).resolve().parent
    for _candidate in (_PROVIDER_DIR / "domain" / "src", _PROVIDER_DIR / "backend" / "src"):
        if _candidate.is_dir() and str(_candidate) not in sys.path:
            sys.path.insert(0, str(_candidate))
    import symple_php_domain.container as container_domain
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
    "symfony.graph_summary",
    "symfony.search_nodes",
    "symfony.node",
    "symfony.neighbors",
    "symfony.impact",
    "symfony.resolve_service",
    "symfony.get_file_diagnostics",
    "symfony.diagnose_project",
    "symfony.check_status",
    "docs.list",
    "docs.outline",
    "docs.read_section",
    "docs.search",
    "docs.check_links",
    "docs.references",
    "docs.replace_section",
    "docs.insert_section",
    "ast.php",
    "ast.twig",
    "ast.yaml",
    "ast.config_outline",
    "intel.briefing",
    "intel.anomalies",
    "intel.domains",
    "intel.trace",
    "intel.simulate",
    "intel.evolution",
    "intel.invariants",
    "intel.overlay",
    "intel.drift",
    "intel.calibrate",
    "intel.rename_route",
    "intel.rename_template",
    "intel.rename_parameter",
    "edit.delete_lines",
    "edit.insert_at_line",
    "edit.replace_lines",
]
EXCLUDED_REGEX_APIS = [
    "fs.search_for_pattern",
    "edit.replace_in_files",
]


def allow_regex_search(project=PROJECT):
    return container_domain.allow_regex_search(Path(project))


def configured_excluded_apis(project=PROJECT):
    return [] if allow_regex_search(project) else list(EXCLUDED_REGEX_APIS)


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
    return container_domain.configured_state_dir(Path(project))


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
            "excluded_apis": configured_excluded_apis(PROJECT),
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
