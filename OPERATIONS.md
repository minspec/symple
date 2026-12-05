# Operations Reference (`xormania/symfony-dev`)

For installation and `extra.symfony-dev` configuration examples, see [README.md](README.md). Use this reference to run a specific integration yourself or inspect what the package does in your application.

| Task | Instructions |
| --- | --- |
| Connect an MCP client or use a separate Docker host | [Set up and inspect the development environment](#set-up-and-inspect-the-development-environment) and [Prepare the providers on the Docker host](#prepare-the-providers-on-the-docker-host). |
| Inspect PHP, Twig or compiled Symfony wiring | [Inspect and change source](#inspect-and-change-source) · [Prepare compiled Symfony facts](#prepare-compiled-symfony-facts) |
| Verify a feature or diagnose a failed request | [Diagnose a request](#diagnose-a-request) · [Browser diagnostics](#browser-diagnostics) |
| Discover native Maker or Mate definitions | [Native capability metadata](#native-capability-metadata) |
| Remove the development package or reconnect later | [Detach before removing symfony-dev](#detach-before-removing-symfony-dev) |

Use these tools in the consuming application's checkout, under its instructions and authorized task scope. Run commands with its configured PHP runtime; in a containerized project, use the PHP container so installed extensions, paths and generated Symfony artifacts match the application.

The standalone CLI defaults project operations to the current directory. It requires a real `composer.json` and never searches parent directories. Select the intended application explicitly with `--project-root` when working across applications or worktrees. Mate binds the same operations to its `%mate.root_dir%`.

## Set up and inspect the development environment

By default (`extra.symfony-dev.auto-setup: false`), installing `xormania/symfony-dev` writes no project files and does not initialize Symfony AI Mate — it only refreshes Mate discovery if `mate/extensions.php` already exists. To initialize Mate on a fresh checkout, run `vendor/bin/mate init` and `vendor/bin/mate discover --composer` (or opt into `extra.symfony-dev.auto-setup: true`). Use `setup` to preview proposed files, inspect dependency compatibility, reconcile configuration, or add a Serena MCP binding without running Composer or Symfony:

```sh
vendor/bin/mate init
vendor/bin/mate discover --composer
vendor/bin/symfony-dev setup --project-root=/app --format=json
vendor/bin/symfony-dev setup --project-root=/app --apply --format=json
vendor/bin/symfony-dev environment --project-root=/app --format=json
vendor/bin/symfony-dev environment --project-root=/app --probe --trust-project-code --format=json
```

`--apply` writes the proposed project configuration for enabled modules and preserves existing application files. Set `extra.symfony-dev.auto-setup` to `true` in `composer.json` only if you want Composer install/update to initialize Mate and bootstrap missing configuration automatically.

`xormania/symfony-dev` requires Symfony's debug pack and the Monolog Mate extension as part of its Composer installation. Symfony Flex can replace the debug pack and its nested profiler pack with direct component requirements. Setup and environment inspection report the installed components even when neither pack name appears in the lock. If a fork or the application itself provides or replaces a component, the report identifies which package satisfies Composer's constraint.

When Flex first applies a recipe for a development-only dependency during an `auto-setup: true` install, `symfony-dev` preserves existing application files and scopes newly added bundle registrations to `dev` and `test`, keeping cold `--no-dev` production deployments bootable.

`environment` reports per-module readiness and preparation state. `--probe` adds native execution checks and requires `--trust-project-code`. Probes also run Docker-backed version checks for Mago and Serena, which can acquire provider images on first use.

`--client=none|claude|codex|custom` selects an optional Serena MCP registration. Use `--server-name` to override `extra.symfony-dev.server-name` and `--mcp-file` / `--mcp-format` for custom client files without colliding with sibling MCP servers. For setup executed in a PHP container, provide both the selected application path and the host checkout path:

```sh
vendor/bin/symfony-dev setup --project-root=/app --host-project-root=/home/me/projects/app \
    --client=codex --apply --format=json
```

`--host-project-root` affects only generated MCP paths and client working-directory settings. Setup validates its path form but does not verify that host path from the container; `mcp_binding.verified` remains `false`.

The separate `--save-project-trust` option inserts the launcher's `--trust-project-code` flag into newly generated Serena bindings. Saving it authorizes code at the selected path on every future connection, including later checkouts, with no commit binding or expiry. New bindings without saved permission refuse to start until authorized. Existing bindings are preserved: adding `--save-project-trust` later does not update them, and omitting it does not revoke earlier permission. To revoke recurring permission, remove `--trust-project-code` from saved arguments and stop any already running Serena provider.

The corresponding Mate tools are `symfony_dev_project`, `symfony_dev_setup`, `symfony_dev_detach`, `symfony_dev_environment`, `symfony_dev_prepare`, `symfony_dev_tools`, and `symfony_dev_browser_diagnostics`.

### Custom Composer directories

With a project-local custom `vendor-dir`, invoke `symfony-dev mate` in Composer's configured binary directory. Mate 1.0 Beta1 resolves extension files under `<application>/vendor`; during a development install, `symfony-dev` creates a tracked relative `vendor` compatibility link only when `extra.symfony-dev.auto-setup` is `true` and the path is unused, preserving any pre-existing directory, file, or foreign symlink. With the default `auto-setup: false`, no `vendor` link is created automatically: standalone `<bin-dir>/symfony-dev` commands work without it, while Mate requires either creating a relative `vendor` symlink pointing to the configured `vendor-dir` before running `<bin-dir>/symfony-dev mate init` and `<bin-dir>/symfony-dev mate discover --composer` or opting into `extra.symfony-dev.auto-setup: true`. `symfony-dev detach --apply` and Composer plugin uninstall remove only an identifiable `symfony-dev`-created compatibility link.

## Prepare the providers on the Docker host

Composer installs `vendor/bin/mago` for native CLI use in the application. The `vendor/bin/symfony-dev-mago` launcher uses Docker for isolated CLI checks and the Serena language server.

```sh
vendor/bin/symfony-dev-mago pull
vendor/bin/symfony-dev-mago version
vendor/bin/symfony-dev-mago version serena
```

The CLI provider uses the official digest-pinned Mago 1.61.0 binary in PHP 8.6.0. The Serena provider builds language-server and extension support from Mago 1.61.0 and pins upstream Serena at `46f5dca7`. Both recipes and Serena's dependency lock ship in the package. `SYMFONY_DEV_MAGO_IMAGE` selects a compatible custom image for both providers. See [the Serena Dockerfile](resources/mago/serena/Dockerfile).

## Inspect and change source

`vendor/bin/symfony-dev-mago` mounts the checkout read-only by default. Application commands require `--trust-project-code`; mutating operations separately require `--write` before the command. Pass `--config FILE` (or set `SYMFONY_DEV_MAGO_CONFIG`) when using a non-default Mago configuration path.

```sh
vendor/bin/symfony-dev-mago --trust-project-code check
vendor/bin/symfony-dev-mago --trust-project-code analyze --reporting-format json
vendor/bin/symfony-dev-mago --trust-project-code lint --reporting-format json src/
vendor/bin/symfony-dev-mago --trust-project-code twig:lint templates/
vendor/bin/symfony-dev-mago --trust-project-code --write format src/
vendor/bin/symfony-dev-mago --trust-project-code --write fix src/
vendor/bin/symfony-dev-mago --trust-project-code --write twig:fmt templates/
vendor/bin/symfony-dev-mago --trust-project-code serena
```

## Prepare compiled Symfony facts

```sh
vendor/bin/symfony-dev prepare --project-root=/app --trust-project-code --format=json
```

Preparation runs the application's PHP binary against its Symfony Console in dev/debug mode, captures the ordinary and `--types` service views in private temporary storage, and invokes the installed wiring exporter with the application's Composer autoloader. The worker requires exact `carthage-software/mago:1.61.0` and `byte-kitsune/mago-symfony-wiring:1.3.0`.

Successful preparation activates `<state-dir>/mago/config.toml` and publishes the sanitized container reference and manifest without clearing Symfony caches, profiles, or logs. Freshness checks hash tracked application source, configuration, Composer autoload paths, Composer metadata, SDK/wiring source, and root Mago config while excluding `.env*` files and `config/secrets/`. The packaged Serena graph guard verifies preparation independently using provider-owned code (`php -n`) without loading application PHP.

## Diagnose a request

1. Reproduce the failure in the served environment and record its URL, HTTP status, and exact `X-Debug-Token`.
2. Read that exact profile through Mate (`symfony-profiler://profile/<token>`) rather than assuming the newest profile matches.
3. Preserve failed profiles and logs before any explicit cache reset.
4. Trace declarations and callers with Serena/Mago, add a failing regression test, repair the source, and verify a fresh request.

## Browser diagnostics

Run a quick headless visit against a running HTTP(S) application with no application npm dependency required:

```sh
vendor/bin/symfony-dev-browser http://127.0.0.1:8000/
vendor/bin/symfony-dev browser-diagnostics var/symfony-dev/browser-diagnostics.json --format=json
vendor/bin/mate tools:call symfony_dev_browser_diagnostics --path=var/symfony-dev/browser-diagnostics.json --format=json
```

Use `--docker` to run Chromium with its packaged system libraries, `--wait-for SELECTOR` for pages that finish rendering after load, and `--output PATH` (ending in `browser-diagnostics.json`) for a custom capture path. Exit codes: `0` for a clean visit, `1` for a visit with findings, and `2` for a command or runtime error.

For application Playwright tests, import `test` and `expect` from the configured `browser-bridge` (default `.symfony-dev/browser.mjs`) and run with `PROFILER_COLLECT=1`.

## Native capability metadata

`tools` is blocked by default (`status: incomplete`) without booting application PHP. Pass `--trust-project-code` (Mate: `trustProjectCode=true`) for an authorized checkout to run fixed bounded metadata commands:

| Kind | Listing | Exact detail |
| --- | --- | --- |
| Maker | `php bin/console list make --format=json --no-interaction` | `php bin/console help make:controller --format=json --no-interaction` |
| Mate | `php vendor/bin/mate tools:list --format=json` | `php vendor/bin/mate tools:inspect <exact-name> --format=json` |

## Detach before removing symfony-dev

Stop any running Serena provider, review the detachment plan, apply it, and then remove the package:

```sh
vendor/bin/symfony-dev detach --format=json
vendor/bin/symfony-dev detach --apply --format=json
composer remove --dev xormania/symfony-dev
```

A completed apply removes setup-owned integrations recorded in `<state-dir>/setup-ownership.json`, leaves sibling MCP servers and application-owned customizations untouched, neutralizes the Playwright bridge to re-export native `@playwright/test`, and removes any identifiable `symfony-dev`-created `vendor` compatibility link.

## CLI command reference

Run `vendor/bin/symfony-dev <command> --help` for the installed version. Square brackets indicate inputs the Console parser accepts as optional.

<!-- BEGIN SYMFONY-DEV COMMAND REFERENCE -->

### `browser-diagnostics`

Read a local browser-diagnostics.json capture with exact Symfony profile URIs.

- `[<path>]` — Project-relative path to browser-diagnostics.json (defaults to extra.symfony-dev.browser-output)
- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory

### `detach`

Plan or detach managed integrations before removing xormania/symfony-dev.

- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--apply]` — Apply the detachment plan after reviewing listed paths

### `environment`

Inspect development capabilities and optionally probe native entry points.

- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--trust-project-code]` — Acknowledge execution of this trusted application and its native tools
- `[--probe]` — Run native entry-point probes; requires --trust-project-code

### `inspect`

Inspect the selected application metadata and extra.symfony-dev configuration.

- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory

### `mate`

Run the installed Symfony AI Mate in the consuming application.

- `[<arguments>...]` — Mate command and its arguments or options

### `prepare`

Refresh sanitized compiled Symfony wiring for Mago/Serena.

- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--trust-project-code]` — Acknowledge execution of this trusted application and its native tools

### `setup`

Plan or configure enabled development modules; preserve existing files.

- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--apply]` — Apply the proposed project configuration
- `[--save-project-trust]` — Save execution permission in new Serena bindings for future connections
- `[--client CLIENT]` — none, claude, codex, or custom
- `[--server-name SERVER-NAME]` — Override the MCP server key (defaults to extra.symfony-dev.server-name)
- `[--mcp-file MCP-FILE]` — Project-relative MCP config path (required for --client=custom)
- `[--mcp-format MCP-FORMAT]` — json or toml (inferred from client/extension when omitted)
- `[--host-project-root HOST-PROJECT-ROOT]` — Absolute checkout path on the MCP/Docker host when application PHP runs elsewhere

### `tools`

Discover native Maker/Mate metadata by executing trusted project PHP.

- `[--format FORMAT]` — text or json
- `[--project-root PROJECT-ROOT]` — Explicit application directory; defaults to current directory
- `[--kind KIND]` — maker or mate
- `[--name NAME]` — Exact name for native parameter definitions
- `[--limit LIMIT]` — List limit (1–50)
- `[--trust-project-code]` — Acknowledge booting this trusted checkout to discover native metadata

<!-- END SYMFONY-DEV COMMAND REFERENCE -->
