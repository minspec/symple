"""Verify one tracked method in an isolated project provider session."""
import asyncio
import json
import os
from pathlib import Path
import re
import subprocess
import sys


HINTS = {
    "installation": "Check Docker and run symple-mago version serena on the host.",
    "configuration": "Review symple setup and setup --apply in application PHP. Use a regular PHP file and Class/method.",
    "binding": "Reconcile the generated mcp.json command and arguments with this host checkout and Mago configuration.",
    "symfony_wiring": "Run symple prepare --trust-project-code in application PHP, then retry the same lookup.",
    "analyzer": "Check that mago.toml loads the prepared symple-wiring host and that Mago can start its extensions.",
    "launcher": "The project Serena MCP session could not start. Check the launcher and provider image.",
    "language_server": "No active Mago server returned a symbol overview. Check the file scope and language server startup.",
    "symbol": "The project provider could not complete the method lookup.",
}


def project_file(root, relative):
    path = root / relative
    if not path.is_relative_to(root) or path.resolve(strict=True) != path or not path.is_file():
        raise ValueError("Expected a regular project file")
    return path


def read_json(root, relative):
    path = project_file(root, relative)
    if path.stat().st_size > 1_048_576:
        raise ValueError("Oversized configuration")
    return json.loads(path.read_bytes())


def check_binding(root, state, host, config):
    # Inspect only the project binding. Never execute a saved command or inherit its permissions.
    composer = read_json(root, "composer.json")
    options = composer.get("extra", {}).get("symple", {})
    directories = composer.get("config", {})
    binary = directories.get("bin-dir", directories.get("vendor-dir", "vendor") + "/bin")
    launcher = project_file(root, Path(binary) / "symple-mago")
    binding = state + "/mcp.json"
    receipt = state + "/setup-ownership.json"
    meta = read_json(root, receipt)["meta"] if (root / receipt).exists() else {}
    server = meta.get(binding, {}).get("server_name", options.get("server-name", "symple-mago"))
    entry = read_json(root, binding)["mcpServers"][server]
    args = ["--project-root", host]
    if config != "mago.toml":
        args.extend(["--config", config])
    return (entry["command"] == str(Path(host) / launcher.relative_to(root))
            and entry["args"] in (args + ["serena"], args + ["--trust-project-code", "serena"]))


def check_analyzer(state):
    # Serena launches Mago from the workspace root. Check the actual merged configuration
    # and worker startup, even when a matching preparation manifest exists.
    command = subprocess.run(["mago", "config", "--show", "extension-hosts"], capture_output=True, check=True, timeout=30)
    wiring = json.loads(command.stdout)["symple-wiring"]
    if wiring["enabled"] is not True or wiring["command"][-1] != state + "/mago/worker.php":
        return False
    subprocess.run(["mago", "extension", "validate"], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                   timeout=60, check=True)
    return True


async def lookup(client, checks, path, method):
    async def call(tool, arguments):
        response = await client.call_tool(tool, arguments)
        if response.is_error:
            raise RuntimeError("MCP request failed")
        return "\n".join(item.text for item in response.content if item.type == "text")

    await client.initialize()
    instructions = await call("initial_instructions", {})
    session = re.search(r"session(?:\s+id)?[^\n]{0,40}?[\x60'\"]([a-zA-Z0-9_-]+)[\x60'\"]", instructions, re.I)
    if not session:
        return
    checks["launcher"] = "started"
    if "Active language servers: symple-php." not in instructions.splitlines():
        checks["language_server"] = "inactive"
        return

    async def repl(code):
        return json.loads(await call("serena_repl", {"session": session[1], "code": code}))

    overview = await repl(f"s.lsp.get_symbols_overview({path!r}, depth=1)")
    if not isinstance(overview, dict) or not any(isinstance(group, list) and group for group in overview.values()):
        return
    checks["language_server"] = "symple-php"
    result = await repl(f"s.lsp.find_symbol({method!r}, relative_path={path!r}, include_body=False)")
    if not isinstance(result, list):
        return
    if not result:
        checks["symbol"] = "missing"
    for item in result:
        if (item["relative_path"] == path and item["kind"] == "Method"
                and (item["name_path"] == method or item["name_path"].endswith("/" + method))):
            checks["symbol"] = "resolved"
            return


async def verify(checks, host, config, path, method):
    # Imported only inside the pinned provider image, never from the mounted application.
    from symple_php_domain.container import configured_state_dir
    from symple_php_domain.freshness import PROJECT, preparation_generation
    from mcp import ClientSession, StdioServerParameters
    from mcp.client.stdio import stdio_client

    checks["installation"] = "available"
    root = PROJECT
    project_file(root, config)
    project_file(root, path)
    if not re.fullmatch(r"[^\W\d]\w*/[^\W\d]\w*", method):
        return
    state = configured_state_dir(root)
    checks["configuration"] = "present"
    if not check_binding(root, state, host, config):
        return
    checks["binding"] = "matched"
    checks["symfony_wiring"] = "stale_or_unavailable"
    generation = preparation_generation(root, trust_project_code=True)
    if not generation:
        checks["symfony_wiring"] = "unprepared"
        return
    checks["symfony_wiring"] = "fresh"
    if not check_analyzer(state):
        return
    checks["analyzer"] = "started"
    params = StdioServerParameters(command=sys.executable, args=["/opt/provider/start.py", "--trust-project-code"],
                                   cwd=str(root), env=dict(os.environ))
    try:
        with open(os.devnull, "w") as log:
            async with asyncio.timeout(120), stdio_client(params, errlog=log) as streams, ClientSession(*streams) as client:
                await lookup(client, checks, path, method)
    finally:
        # A concurrent save or another preparation invalidates even a successful lookup.
        checks["symfony_wiring"] = "stale_or_unavailable"
        if preparation_generation(root, trust_project_code=True) == generation:
            checks["symfony_wiring"] = "fresh"


def main(argv):
    if len(argv) != 5 or argv[0] != "--trust-project-code":
        raise SystemExit("Use symple-mago --trust-project-code verify FILE CLASS/METHOD.")
    checks = dict.fromkeys(HINTS, "not_run")
    try:
        asyncio.run(verify(checks, *argv[1:]))
    except Exception:
        # Never echo provider logs, application configuration, session IDs or source.
        if checks["symbol"] != "not_run":
            checks["symbol"] = "failed"
    incomplete = {"not_run", "inactive", "missing", "failed", "unprepared", "stale_or_unavailable"}
    failure = next((key for key, value in checks.items() if value in incomplete), None)
    if failure and checks[failure] == "not_run":
        checks[failure] = "failed"
    summary = HINTS[failure] if failure else "A fresh project session resolved the requested PHP method."
    if failure == "symbol" and checks["symbol"] == "missing":
        summary = "No matching method in this file. Check the class and method names."
    print(json.dumps({"status": "incomplete" if failure else "completed", "checks": checks,
                      "file": argv[3], "method": argv[4], "summary": summary}))
    return 2 if failure else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
