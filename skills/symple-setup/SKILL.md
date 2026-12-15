---
name: symple-setup
description: Use when configuring Mago, Serena MCP/LSP, browser diagnostics, or Symfony profiler/Maker/Mate tooling in a Symfony application.
---

# Set up Symfony development tooling

Follow the consuming application's instructions, authorized task and runtime. Preserve its configuration.

## Procedure

1. Identify the application root, PHP/Composer invocation, and any `extra.symple` overrides in `composer.json`.
2. Before installing or upgrading, explain that development installs configure Symple and initialize
   and discover Mate automatically. To opt out, run `composer config --json extra.symple.auto-setup false`
   first. Respect an existing opt-out. Check readiness with `symple_environment` or
   `vendor/bin/symple environment --format=json`.
3. For manual setup or further changes, preview `symple_setup` (read-only plan). Customize `--client` (`none`, `claude`,
   `codex`, or `custom` + `--mcp-file`), `--server-name`, and `--host-project-root` (when PHP runs inside Docker)
   to avoid colliding with existing MCP servers. Apply authorized changes with `--apply`.
4. Only pass `--save-project-trust` when recurring Serena execution permission for this checkout (including later
   commits at the same path) is explicitly authorized.
5. Run `vendor/bin/symple prepare --trust-project-code --format=json` in the application PHP runtime when
   compiled Symfony container wiring is needed for Mago/Serena.
6. On the Docker host, check a Git-tracked file and a method declared in it with
   `vendor/bin/symple-mago --trust-project-code verify FILE CLASS/METHOD`. Expect exit 0 and
   `checks.symbol` set to `resolved`. Check any existing client connection separately.
