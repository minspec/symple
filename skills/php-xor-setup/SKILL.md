---
name: php-xor-setup
description: Use when configuring Mago, Serena MCP/LSP, browser diagnostics, or Symfony profiler/Maker/Mate tooling in a Symfony application.
---

# Set up Symfony development tooling

Follow the consuming application's instructions, authorized task and runtime. Preserve its configuration.

## Procedure

1. Identify the application root, PHP/Composer invocation, and any `extra.php-xor` overrides in `composer.json`.
2. Inspect current readiness with `php_xor_environment` (or `vendor/bin/php-xor environment --format=json`).
3. Preview configuration changes with `php_xor_setup` (read-only plan). Customize `--client` (`none`, `claude`,
   `codex`, or `custom` + `--mcp-file`), `--server-name`, and `--host-project-root` (when PHP runs inside Docker)
   to avoid colliding with existing MCP servers. Apply authorized changes with `--apply`.
4. Only pass `--save-project-trust` when recurring Serena execution permission for this checkout (including later
   commits at the same path) is explicitly authorized.
5. Run `vendor/bin/php-xor prepare --trust-project-code --format=json` in the application PHP runtime when
   compiled Symfony container wiring is needed for Mago/Serena.
6. Confirm Serena connects and resolves a known symbol from this checkout before relying on it.
