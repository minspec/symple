# Composer package configuration

## Composer installation

**To opt out of automatic setup**, run `composer config --json extra.symple.auto-setup false` in the application before installing or upgrading.
Otherwise development installs and updates can create Symple configuration and initialize Mate. Discovery can change skills and project instructions.

Follow the [installation guide](../README.md#install) for Symfony development builds, runtime bundles and plugin decisions.
Install Symple as a development dependency. A clean `composer install --no-dev` must still load every bundle enabled in production.

| Direct requirement | Constraint |
| --- | --- |
| `php` | `>=8.6.1` |
| `ext-uri` | `*` |
| `byte-kitsune/mago-symfony-wiring` | `1.3.2` |
| `carthage-software/mago` | `1.68.0` |
| `composer` | `^2.11.4` |
| `composer-plugin-api` | `^2.11` |
| `composer/composer` | `^2.11.4` |
| `nikic/php-parser` | `^5.10` |
| `symfony/ai-mate` | `^1.0.0-BETA1` |
| `symfony/ai-mate-composer-plugin` | `^1.0.0-BETA1` |
| `symfony/ai-monolog-mate-extension` | `^1.0.0-BETA1` |
| `symfony/ai-symfony-mate-extension` | `^1.0.0-BETA1` |
| `symfony/console` | `8.3.*@dev` |
| `symfony/debug-pack` | `^1.1` |
| `symfony/framework-bundle` | `8.3.*@dev` |
| `symfony/http-kernel` | `8.3.*@dev` |
| `symfony/maker-bundle` | `^1.68` |
| `symfony/process` | `8.3.*@dev` |
| `symfony/yaml` | `8.3.*@dev` |
| `twig/twig` | `^4.0.0-BETA3` |

`minspec/symple` declares the executables `symple`, `symple-mago`, `symple-browser`. Composer exposes them in your application's binary directory, normally `vendor/bin`.

## Manual development setup

Run `vendor/bin/symple setup --format=json` to see the proposed configuration and installed dependency evidence for your application.

Composer supplies the development tools listed above. Symfony Flex may unpack the debug and profiler packs into their component packages.
With `extra.symple.auto-setup` set to `false`, Symple skips automatic setup and discovery. Composer and Flex can still change project files.
After reviewing the plan, run `vendor/bin/symple setup --apply` to apply the proposed configuration once.
To restore automatic setup on future development installs, run `composer config --json extra.symple.auto-setup true`.

## Per-application `extra.symple` options

Every directory, filename, MCP server key, module toggle, and automatic bootstrap policy can be customized in `composer.json` under `extra.symple`:

| Key | Default | Purpose |
| --- | --- | --- |
| `state-dir` | `.symple` | Project-relative state directory for MCP bindings, browser bridge, Mago wiring, and ownership receipts |
| `server-name` | `symple-mago` | Default MCP server key in generated client configuration |
| `mago-config` | `mago.toml` | Project-relative root Mago configuration file |
| `profiler-config` | `packages/dev/symple` | Config path stem under the Symfony config directory for fallback dev profiler settings |
| `browser-bridge` | `.symple/browser.mjs` | Project-relative Playwright diagnostic bridge module |
| `browser-output` | `var/symple/browser-diagnostics.json` | Default project-relative output path for headless browser diagnostics |
| `auto-setup` | `true` | Configure the project and initialize and discover Mate on development installs and updates. Set to false for manual setup. |
| `allow-regex-search` | `false` | Keep Serena regex search/bulk-replace APIs (`fs.search_for_pattern`, `edit.replace_in_files`) disabled by default in favor of graph, AST, and docs facades; set to true to re-enable them. |
| `extensions` | `[]` | Ordered Composer class names implementing WorkspaceExtension. Only explicitly trusted workspace operations load them. |
| `disabled-adapters` | `[]` | Adapter IDs disabled after extensions run, for example `observer:coverage_strength`. |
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

Paths are relative to the selected application and reflect default `extra.symple` settings and the default Symfony config directory. Your setup plan shows the exact paths for your application and client.

| Setting | Application path |
| --- | --- |
| Mago source paths and exclusions | `mago.toml` |
| Mago configuration for Symfony wiring | `.symple/mago/config.toml` |
| MCP server definitions for manual client setup | `.symple/mcp.json` |
| Claude MCP configuration | `.mcp.json` |
| Codex MCP configuration | `.codex/config.toml` |
| Playwright browser diagnostics bridge | `.symple/browser.mjs` |
| Development profiler configuration supplied by symple | `config/packages/dev/symple.php` |

An application's existing `framework.profiler` settings take precedence. With `symple`'s fallback configuration, set `PROFILER_COLLECT=1` on the local Symfony server to collect profiles during a diagnostic run. See [browser diagnostics](../OPERATIONS.md#browser-diagnostics).

## Provider images

The launcher uses these local image tags by default. Set `SYMPLE_MAGO_IMAGE` on the Docker host to select a compatible custom image for both providers.

| Provider | Default image |
| --- | --- |
| Mago CLI | `symple-mago-cli:1.68.0-php8.6.1` |
| Serena | `symple-mago-serena:1.68.0-d7cb7a7-20` |

Run `vendor/bin/symple-mago image cli` or `vendor/bin/symple-mago image serena` to see the selection on your host.
See [provider preparation](../OPERATIONS.md#prepare-the-providers-on-the-docker-host) to build or pull it.
