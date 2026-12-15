# Give a coding agent its first `symple` task

Start with one route or controller in your Symfony application. This walkthrough covers installing the
development tooling, confirming which checkout the agent inspects, running read-only static analysis and
browser diagnostics, and cleanly detaching managed files if you later remove the package.

## Install and inspect the setup plan

Start with the [installation guide](../README.md#install). Review the runtime bundles, scoped Mate
beta requirements and both Composer plugin decisions with the application owner. Flex can update
configuration even with Symple's automatic setup disabled. Check the clean production install.

Initialize Mate if you plan to call its tools. Discovery can write `AGENTS.md`, `CLAUDE.md` and
installed skills, including during later Composer installs. Review the diff and preview Symple's plan.

```sh
vendor/bin/mate init
vendor/bin/mate discover --composer
vendor/bin/symple setup --format=json
```

Apply the reviewed plan with `vendor/bin/symple setup --apply --format=json` when authorized.

Customize state directories, MCP server names, `mago.toml`, profiler config paths, browser bridge paths,
or enabled modules through `extra.symple` in `composer.json` (see
[docs/CONFIGURATION.md](CONFIGURATION.md)).

## Confirm which application the agent sees

Ask the agent to run these read-only commands in the application's PHP environment from the directory
containing `composer.json` (or from `vendor/bin/symple mate` when `vendor-dir` is relocated):

```sh
vendor/bin/mate tools:call symple_project --format=json
vendor/bin/symple environment --format=json
```

`vendor/bin/symple inspect --format=json` provides the same project metadata standalone without
initializing Mate. `symple_project` (and `inspect`) reports the detected application root (`data.root`),
Symfony/Composer paths, and resolved `extra.symple` settings. Compare `data.root` with the checkout
serving your application (using container paths when PHP runs inside Docker). To inspect another checkout,
pass `--project-root`.

## Connect an MCP client without collisions

Connect Claude Code, Codex, or any custom JSON/TOML MCP client while preserving all existing sibling
servers:

```sh
# Claude Code (.mcp.json)
vendor/bin/symple setup --client=claude --apply --format=json

# Codex (.codex/config.toml)
vendor/bin/symple setup --client=codex --apply --format=json

# Custom MCP client (JSON or TOML)
vendor/bin/symple setup --client=custom --mcp-file=.cursor/mcp.json --server-name=app-mago --apply --format=json
```

Pass `--host-project-root=<host-path>` when setup runs inside a container whose mount path differs from
the host path used by the MCP client.

## Prepare compiled Symfony container wiring

Before asking Serena or Mago for Symfony-aware container and symbol analysis, prepare the compiled
wiring artifacts:

```sh
vendor/bin/symple prepare --trust-project-code --format=json
```

Read-only Mago static checks and Serena queries run without source write access unless `--write` is
explicitly granted. Application code execution always requires explicit `--trust-project-code`.

## Give the agent a read-only diagnostic task

> Visit `/health` (or one route in this Symfony app) with
> `vendor/bin/symple-browser http://127.0.0.1:8000/health`, then inspect the emitted capture using
> `vendor/bin/symple browser-diagnostics --format=json` or `symple_browser_diagnostics`.
> Report the HTTP status, any console/page/network errors, and the correlated Symfony profiler summary
> (controller, route, and status) without modifying application files.

## Detach cleanly before removing the package

When retiring `minspec/symple` from an application, preview and apply detachment first so only
package-owned files and MCP entries are removed while customized files and sibling MCP servers stay
intact:

```sh
vendor/bin/symple detach --format=json
vendor/bin/symple detach --apply --format=json
composer remove --dev minspec/symple
```
