# Changelog

All notable changes to `xormania/php-xor` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.1.0] - 2026-12-07

### Added

- Standalone, UXor-independent Composer development package `xormania/php-xor` (`Xormania\PhpXor\`)
  configurable via `extra.php-xor` (`state-dir`, `server-name`, `mago-config`, `profiler-config`,
  `browser-bridge`, `browser-output`, `auto-setup`, and `modules`).
- Opt-in Composer bootstrap (`auto-setup: false` by default) with explicit reviewable setup, custom
  JSON/TOML MCP client configuration (`--client=claude|codex|custom`), ownership receipts, and clean
  detachment (`vendor/bin/php-xor setup` and `vendor/bin/php-xor detach`).
- Pinned Mago (`1.61.0`) and compiled Symfony wiring (`1.3.0`) preparation, container launchers
  (`vendor/bin/php-xor-mago`, `vendor/bin/php-xor-browser`), Serena MCP/LSP provider, headless
  Playwright diagnostics with Symfony profiler correlation, Mate tools, and bundled Mate skills.
- Static GitHub Pages documentation site (`website/`) with responsive navigation, SEO/AEO exports,
  and automated release and Pages deployment workflows.
- Full PHPUnit test suite, standalone consumer harness (`dev/`), exported Composer archive verifier
  (`tools/check-package.py`), and repository quality, security, and attribution gates.

### Security

- Pinned Serena `filelock` (`4.3.3`) with `uv.lock` auditing (`tools/audit-uv-lock.py`) and strict
  execution-trust (`--trust-project-code`) and write (`--write` / `setup --apply`) boundaries.

[Unreleased]: https://github.com/xormania/php-xor/compare/0.1.0...HEAD
[0.1.0]: https://github.com/xormania/php-xor/releases/tag/0.1.0
