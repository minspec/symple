# Composer package configuration

## Composer installation

Installing `xormania/symfony-dev` with `composer require --dev` puts the package in your application's development dependencies.
Composer checks the platform requirements and resolves the required packages against your application's own constraints.
Follow [README.md](../README.md) for the installation command.

| Direct requirement | Constraint |
| --- | --- |
| `php` | `>=8.4` |
| `byte-kitsune/mago-symfony-wiring` | `1.3.0` |
| `carthage-software/mago` | `1.61.0` |
| `composer` | `^2.8.2` |
| `composer-plugin-api` | `^2.1` |
| `composer/composer` | `^2.11.2` |
| `symfony/ai-mate` | `^1.0.0-BETA1` |
| `symfony/ai-mate-composer-plugin` | `^1.0.0-BETA1` |
| `symfony/ai-monolog-mate-extension` | `^1.0.0-BETA1` |
| `symfony/ai-symfony-mate-extension` | `^1.0.0-BETA1` |
| `symfony/console` | `^7.4 \|\| ^8.0` |
| `symfony/debug-pack` | `^1.1` |
| `symfony/maker-bundle` | `^1.68` |
| `symfony/process` | `^7.4 \|\| ^8.0` |
| `symfony/yaml` | `^7.4 \|\| ^8.0` |

`xormania/symfony-dev` declares the executables `symfony-dev`, `symfony-dev-mago`, `symfony-dev-browser`. Composer exposes them in your application's binary directory, normally `vendor/bin`.

## Optional development setup

Run `vendor/bin/symfony-dev setup --format=json` to see the proposed configuration and installed dependency evidence for your application.

Composer supplies the development tools listed above. Symfony Flex may unpack the debug and profiler packs into their component packages.
By default, `extra.symfony-dev.auto-setup` is `false`, so installation leaves application configuration untouched until you review and apply the plan.
After reviewing the plan, run `vendor/bin/symfony-dev setup --apply` to apply the proposed configuration.

## Per-application `extra.symfony-dev` options

Every directory, filename, MCP server key, module toggle, and automatic bootstrap policy can be customized in `composer.json` under `extra.symfony-dev`:

| Key | Default | Purpose |
| --- | --- | --- |
| `state-dir` | `.symfony-dev` | Project-relative state directory for MCP bindings, browser bridge, Mago wiring, and ownership receipts |
| `server-name` | `symfony-dev-mago` | Default MCP server key in generated client configuration |
| `mago-config` | `mago.toml` | Project-relative root Mago configuration file |
| `profiler-config` | `packages/dev/symfony_dev` | Config path stem under the Symfony config directory for fallback dev profiler settings |
| `browser-bridge` | `.symfony-dev/browser.mjs` | Project-relative Playwright diagnostic bridge module |
| `browser-output` | `var/symfony-dev/browser-diagnostics.json` | Default project-relative output path for headless browser diagnostics |
| `auto-setup` | `false` | Opt-in automatic setup on Composer install/update (disabled by default) |
| `modules` | `mago, serena, browser, profiler, debug, maker, monolog` | Map of module names to booleans (all enabled by default) |

## Setup defaults

| Setup option | Default when omitted |
| --- | --- |
| `--format` | `text` |
| `--project-root` | Current working directory |
| `--apply` | `false` |
| `--save-project-trust` | `false` |
| `--client` | `none` |
| `--server-name` | Empty string |
| `--mcp-file` | Empty string |
| `--mcp-format` | Empty string |
| `--host-project-root` | Empty string |

Set `--host-project-root` to the absolute checkout path on the MCP host when that path differs from the one used by application PHP.
See [setup options and permissions](../OPERATIONS.md#setup) before saving permission for future Serena connections.

## Application files

Paths are relative to the selected application and reflect default `extra.symfony-dev` settings and the default Symfony config directory. Your setup plan shows the exact paths for your application and client.

| Setting | Application path |
| --- | --- |
| Mago source paths and exclusions | `mago.toml` |
| Mago configuration for Symfony wiring | `.symfony-dev/mago/config.toml` |
| MCP server definitions for manual client setup | `.symfony-dev/mcp.json` |
| Claude MCP configuration | `.mcp.json` |
| Codex MCP configuration | `.codex/config.toml` |
| Playwright browser diagnostics bridge | `.symfony-dev/browser.mjs` |
| Development profiler configuration supplied by symfony-dev | `config/packages/dev/symfony_dev.php` |

An application's existing `framework.profiler` settings take precedence. With `symfony-dev`'s fallback configuration, set `PROFILER_COLLECT=1` on the local Symfony server to collect profiles during a diagnostic run. See [browser diagnostics](../OPERATIONS.md#browser-diagnostics).

## Provider images

The launcher uses these local image tags by default. Set `SYMFONY_DEV_MAGO_IMAGE` on the Docker host to select a compatible custom image for both providers.

| Provider | Default image |
| --- | --- |
| Mago CLI | `symfony-dev-mago-cli:1.61.0-php8.6.0` |
| Serena | `symfony-dev-mago-serena:1.61.0-46f5dca-7` |

Run `vendor/bin/symfony-dev-mago image cli` or `vendor/bin/symfony-dev-mago image serena` to see the selection on your host.
See [provider preparation](../OPERATIONS.md#prepare-the-providers-on-the-docker-host) to build or pull it.
