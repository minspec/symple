# Changelog

All notable changes to `minspec/symple` (formerly `xormania/php-xor`) are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- The root application can register, decorate, replace and disable workspace adapters. See
  [the extension contract and Symfony integration](README.md#extend-workspace-analysis-in-a-symfony-application).
  Configured PHP extensions require explicit project trust. Rebuild the Serena provider to use
  custom planner actions through `s.intel.refactor(...)`.

### Changed

- Use `intel capabilities` to discover workspace adapters and `intel impact <node>` to trace
  dependencies against disk and unsaved buffers. The same planner now supplies previews and commits.
  Implement `EditPlanner::actions()` in place of `supports()`. Use `Operations::run('refactor', ...)`
  for execution. Calibration receives the active observers. Rebuild the Serena provider for these actions.

- Symple now targets Symfony 8.3.x and requires PHP 8.6.1+ and Composer 2.11.4+. Use the 8.3
  development skeleton or configure your Flex application to allow 8.3 development
  builds. See the [installation guide](README.md#install).
- Twig 4 Beta 3 or newer is required. Install it alongside TwigBundle in the application.
  Analysis follows nested embeds, named arguments, `include_only()` and `render_sandboxed()`.
  Renames use Twig's byte offsets to preserve the surrounding template.
- Mago 1.68 reports active analyzer plugins through `symple-mago --trust-project-code extension list --json`.
  Rebuild the provider images and rerun preparation after updating. Serena runs headless on Python 3.14.
- Attribute queries now include constants, enum cases and properties. Graph analysis and
  refactoring understand partial function application in PHP 8.6.
- YAML searches preserve unquoted date strings. Browser captures use the same URL parsing
  rules as Playwright when matching HTTP requests to routes.

### Removed

- Use `docs section` and `ast yaml`. The `read-section` action and the `yml` and
  `config` language names are gone. YAML queries still read `.yml` files.
- Route analysis and renames recognize `Symfony\Component\Routing\Attribute\Route`
  only. Refactoring uses the same Twig parser as graph and AST analysis.
- Preparation requires a hashed graph with completeness metadata. For a trusted
  application, rerun `vendor/bin/symple prepare --trust-project-code` to rebuild
  older preparations. Evolution history skips unversioned snapshots.
- Setup and detach reject incomplete ownership records. Finish pending refactor
  recovery before upgrading. Journals without an explicit state, original file
  modes or post-write hashes block new commits and cannot authorize a restore.
- Removed the Mate 0.14 upgrade scenario, obsolete verification commands, PHP
  forwarding methods and Serena package-level re-exports. Use Composer 2
  installed metadata and import provider APIs from their defining modules.

### Fixed

- Prepared graphs now trace Symfony UX component tags to their callers and conventional
  templates. Twig analysis understands `props`, component blocks, spread attributes
  and custom tests. Use `ast twig --kind=prop` to find declared props.
- `intel simulate` reports incomplete results for unresolved targets and returns unknown
  risk when it cannot establish an impact or would otherwise report low risk. It
  honors positional CLI arguments and Mate queries when `targets` is empty.
- `intel drift` and `intel overlay` flag uncertainty when a YAML resource import
  could explain a route found only in Symfony's compiled router.

## [0.2.1] - 2026-12-15

### Changed

- **Before installing or upgrading**, run `composer config --json extra.symple.auto-setup false`
  in the application if you want manual setup. Development installs and updates now configure
  Symple and initialize and discover Mate by default, including on upgrades with no explicit setting.
  Mate can update Composer metadata, project instructions and installed skills. An explicit `false`
  skips Symple's automatic setup and discovery. Existing files stay in place.

### Added

- `environment` and `symple_environment` can check the Docker host and application PHP separately
  or combine both reports in Symfony Docker. Native checks remain the default.
- `symple-mago --trust-project-code verify FILE CLASS/METHOD` checks the host binding, Symfony
  wiring and a real PHP method lookup in a fresh Serena session.

### Fixed

- Automatic Mate initialization and discovery no longer start the application's Composer
  autoloader. This keeps unrelated packages' startup files out of both steps.
- Mate discovery now reports PHP version mismatches. A failed application startup preserves
  execution evidence in the combined report.
- The Symfony Flex installation steps keep Twig and Monolog available in production and limit
  beta allowances to four Mate packages. The fresh-install test verifies that the application boots
  without development dependencies.
- The onboarding guide explains how to preserve root instructions during Mate discovery and
  match browser and Turbo requests to their Symfony profiles in Docker.

## [0.2.0] - 2026-12-11

### Changed

- Migrated the GitHub repository, Composer package, PHP namespace, CLI binaries, configuration namespace,
  Mate tools, bundled skills, state paths, container tags, and environment variables from `xormania/php-xor`
  (`Xormania\PhpXor\`, `bin/php-xor*`, `extra.php-xor`, `skills/php-xor-*`) to `minspec/symple`
  (`Minspec\Symple\`, `bin/symple*`, `extra.symple`, `skills/symple-*`).
- Clarified `--no-dev` production behavior across `README.md`, `docs/CONFIGURATION.md`, and `website/site.json`
  (`composer install --no-dev` omits dev packages and binaries from production installs while `config.allow-plugins`
  and stability settings remain in `composer.json` until unset).

## [0.1.1] - 2026-12-11

### Security

- Raised the `composer/composer` requirement to `^2.11.4` (and updated locked manifests) to resolve
  `GHSA-9hpw-685q-356f` (`PKSA-t92s-1vck-jm9n`).

### Changed

- Updated pinned `byte-kitsune/mago-symfony-wiring` from `1.3.0` to `1.3.1` and bumped the default
  Serena image tag to `php-xor-mago-serena:1.61.0-46f5dca-8`.
- Updated the packaged headless browser runtime (`resources/browser/`) and consumer harness (`dev/`)
  to Playwright `1.66.0` (digest-pinned `mcr.microsoft.com/playwright:v1.66.0-noble`), FrankenPHP dev
  image (`dev/images/php/Dockerfile`) to `1.14.1-php8.5.13-trixie`, plus locked Symfony (`8.2.1`),
  PHPUnit (`13.5.2`), and website dependencies.

### Fixed

- Removed hover translation movement on buttons, cards, and links in the static documentation site
  (`website/`).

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

[Unreleased]: https://github.com/minspec/symple/compare/0.2.1...HEAD
[0.2.1]: https://github.com/minspec/symple/compare/0.2.0...0.2.1
[0.2.0]: https://github.com/minspec/symple/compare/0.1.1...0.2.0
[0.1.1]: https://github.com/minspec/symple/compare/0.1.0...0.1.1
[0.1.0]: https://github.com/minspec/symple/releases/tag/0.1.0
