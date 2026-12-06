---
name: php-xor-build
description: Use for Serena/Mago PHP/Twig analysis, compiled Symfony container wiring, and native Maker discovery while building features in a Symfony application.
---

# Navigate and analyze Symfony code

Follow the application's instructions and authorized task.

## Procedure

1. Inspect code with Serena MCP (`php-xor-mago --trust-project-code serena`) and native Mago (`vendor/bin/mago`)
   or containerized `vendor/bin/php-xor-mago --trust-project-code check|lint|analyze`.
2. Refresh compiled Symfony container facts with `vendor/bin/php-xor prepare --trust-project-code` after
   dependency, service configuration, or environment changes.
3. Discover installed Maker options with `php_xor_tools` (`kind=maker`, `trustProjectCode=true`) before
   generating boilerplate.
4. Keep containerized mounts read-only by default; add `--write` before the `php-xor-mago` subcommand only
   for authorized edits, then inspect the diff.
5. Hand off to `mate-php-xor-verify` to verify live HTTP responses, profiles, and browser behavior.
