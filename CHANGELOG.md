# Changelog

All notable changes to `xormania/symfony-dev` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Standalone, UXor-independent Composer development package `xormania/symfony-dev` (`Xormania\SymfonyDev\`)
  configurable via `extra.symfony-dev` (`state-dir`, `server-name`, `mago-config`, `profiler-config`,
  `browser-bridge`, `browser-output`, `auto-setup`, and `modules`).
- Opt-in Composer bootstrap (`auto-setup: false` by default) with explicit reviewable setup, custom
  JSON/TOML MCP client configuration (`--client=claude|codex|custom`), ownership receipts, and clean
  detachment (`vendor/bin/symfony-dev setup` and `vendor/bin/symfony-dev detach`).
- Pinned Mago (`1.61.0`) and compiled Symfony wiring (`1.3.0`) preparation, container launchers
  (`vendor/bin/symfony-dev-mago`, `vendor/bin/symfony-dev-browser`), Serena MCP/LSP provider, headless
  Playwright diagnostics with Symfony profiler correlation, Mate tools, and bundled Mate skills.
- Full PHPUnit test suite, standalone consumer harness (`dev/`), exported Composer archive verifier
  (`tools/check-package.py`), and repository quality, security, and attribution gates.

[Unreleased]: https://github.com/xormania/symfony-dev/commits/main
