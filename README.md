# Symple

Symple is a standalone Composer plugin for developing Symfony applications. Install `minspec/symple`
as a development dependency to check PHP code against your compiled Symfony container, navigate
symbols with Serena and trace browser requests to their Symfony profiles.

Start with the command line. You can also expose the tools through Symfony AI Mate or connect an
MCP client. [Onboarding](https://minspec.github.io/symple/onboarding/) walks through a real
controller and browser visit. The [operations guide](OPERATIONS.md) covers individual commands.

## Install

Symple targets **Symfony 8.3.x** and **Twig 4** with PHP `>=8.6.1` and Composer `^2.11.4`.
For a new application, start with the Symfony development skeleton.

```sh
composer create-project 'symfony/skeleton:8.3.*@dev' my-app
cd my-app
```

The skeleton sets `extra.symfony.require` to `8.3.*`, allows development builds
(`minimum-stability: dev`) and prefers stable releases (`prefer-stable: true`).
Check those settings in an existing Flex application. Run Composer in the application's
PHP runtime and commit the lockfile so everyone uses the same revisions.

**Before installing or upgrading**, decide whether to use automatic setup. It is on by
default for development installs and updates, including existing projects without a setting.
Symple creates missing configuration such as `mago.toml` and `.symple/`, initializes Mate and runs
discovery. Mate can update Composer metadata, skills, `AGENTS.md` and `CLAUDE.md`.

**To opt out**, run this command first. Skip it for automatic setup.

```sh
composer config --json extra.symple.auto-setup false
```

Choose manual setup if you need a different Docker host path or want to
[keep root instructions unchanged](https://minspec.github.io/symple/onboarding/#discover-mate-tools-without-changing-root-instructions).
An existing `false` setting stays in effect. Opting out stops future Symple setup and discovery.
It leaves existing files in place. Composer, Flex and other plugins can still make their own changes.

### Install the development tools

Flex can enable TwigBundle and MonologBundle in every environment. Install them as runtime requirements
first so that production cache clearing can load both bundles. This also puts **Twig 4 Beta 3
or newer** in production. Symple brings in the Mate packages for development.

Review both plugins before continuing. Approving `minspec/symple` and `symfony/ai-mate-composer-plugin`
allows them to execute code during Composer operations. Continue only if you trust both.

<!-- BEGIN SYMPLE INSTALL -->

```sh
composer require 'symfony/twig-bundle:8.3.*' 'twig/twig:^4.0.0-BETA3' symfony/monolog-bundle &&
composer config allow-plugins.minspec/symple true &&
composer config allow-plugins.symfony/ai-mate-composer-plugin true &&
composer require --dev minspec/symple
```

<!-- END SYMPLE INSTALL -->

### Verify the installation

Review the file changes. Confirm that `data.root` points to the intended checkout.

```sh
vendor/bin/symple inspect --format=json
vendor/bin/symple environment --format=json
```

With automatic setup, try `vendor/bin/mate tools:call symple_project --format=json` directly.
You can skip manual setup and Mate initialization. Automatic setup does not save permission to
execute project code in future Serena sessions.

### Manual setup after opting out

The CLI works with automatic setup disabled. To add configuration yourself, preview
`vendor/bin/symple setup --format=json`. To register an MCP client, [choose the client](#configure-any-mcp-client-without-collisions)
before applying setup. For **Symfony Docker**, preview from the host so the binding uses the
path your client can see. This example assumes service `php` mounts the app at `/app`.

```sh
docker compose exec -T php vendor/bin/symple setup --project-root=/app --host-project-root="$PWD" --format=json
```

Repeat the chosen preview with `--apply` after review. To re-enable automatic setup for future
development installs and updates, run `composer config --json extra.symple.auto-setup true`.

### Check a trusted checkout

Refresh the compiled Symfony service information, then check the available tools. Both commands
can execute project code. For **native PHP**, run them from the application root.

```sh
vendor/bin/symple prepare --trust-project-code --format=json
vendor/bin/symple environment --probe --trust-project-code --format=json
```

For **Symfony Docker**, run this pair from the host instead. The PHP service prepares the application.
The host checks its own tools and calls the PHP service for the application checks.

```sh
docker compose exec -T php vendor/bin/symple prepare --project-root=/app --trust-project-code --format=json
vendor/bin/symple environment --runtime=symfony-docker --probe --trust-project-code --format=json
```

Check that preparation reports `data.state` as `ready` and `data.fresh` as true. Run it again after
changes to source files, tests, configuration or dependencies. For a split setup,
[check each runtime](OPERATIONS.md#split-the-checks-between-the-host-and-application-php) if a probe exits 2.
Docker is required for the isolated Mago and Serena providers. Native probes can fetch images on
first use. For split checks, [prepare the images](OPERATIONS.md#prepare-the-providers-on-the-docker-host) on the host first.

| Task | Where to start |
| --- | --- |
| Analyze PHP | Use `vendor/bin/mago` in application PHP or `vendor/bin/symple-mago --trust-project-code check` on the Docker host. |
| Verify a method | Run `vendor/bin/symple-mago --trust-project-code verify FILE CLASS/METHOD` on the Docker host for a [fresh Serena lookup](OPERATIONS.md#verify-a-php-method-in-the-project-provider). |
| Diagnose a request | [Capture a page with Chromium](OPERATIONS.md#browser-diagnostics) and match the response to its Symfony profile. Use Node.js 20+ and npm or the packaged Docker browser. |

### Manual Mate discovery

Only initialize Mate yourself if you opted out and want to use Mate in a fresh project.
If your project maintains its own root instructions, follow the
[Mate setup for existing projects](https://minspec.github.io/symple/onboarding/#discover-mate-tools-without-changing-root-instructions)
before initialization. For a fresh project that accepts the default managed instructions, run
these commands in application PHP.

```sh
vendor/bin/mate init
composer dump-autoload
vendor/bin/mate discover --composer
vendor/bin/mate tools:call symple_project --format=json
```

Review changes to `AGENTS.md`, `CLAUDE.md` and installed skills. Skip initialization if Mate
is already configured. If initialization changed
`composer.json`, review the changes, refresh the lock file and rerun preparation.

### Verify a clean production install

Use a separate clean checkout of the finished project with its lock files, Flex configuration and
production environment. Start without `vendor/` or `var/`. Run these commands in that checkout.

```sh
export APP_ENV=prod APP_DEBUG=0
composer install --no-dev --no-interaction
php bin/console cache:warmup
php bin/console lint:container
php bin/console lint:twig templates
test ! -e vendor/bin/symple
```

Expect each command to succeed. The runtime bundles remain available without Symple or Mate.

## Configure (`extra.symple`)

Customize the managed paths, MCP server key, automatic setup and modules in your application's
`composer.json`. The [configuration reference](https://minspec.github.io/symple/configuration/)
lists the defaults and provider settings.

```json
{
    "extra": {
        "symple": {
            "state-dir": ".symple",
            "server-name": "symple-mago",
            "mago-config": "mago.toml",
            "profiler-config": "packages/dev/symple",
            "browser-bridge": ".symple/browser.mjs",
            "browser-output": "var/symple/browser-diagnostics.json",
            "auto-setup": true,
            "modules": {
                "mago": true,
                "serena": true,
                "browser": true,
                "profiler": true,
                "debug": true,
                "maker": true,
                "monolog": true
            }
        }
    }
}
```

## Configure any MCP client without collisions

Pass `--client=claude`, `--client=codex`, or `--client=custom --mcp-file=<path> [--mcp-format=json|toml]` with an optional `--server-name=<key>`:

```sh
vendor/bin/symple setup --client=custom --mcp-file=.cursor/mcp.json --server-name=app-mago --format=json
vendor/bin/symple setup --client=custom --mcp-file=.cursor/mcp.json --server-name=app-mago --apply --format=json
```

Symple preserves sibling servers and existing customizations. A new Serena binding needs
explicit permission to run project code. See [MCP setup and trust](OPERATIONS.md#set-up-and-inspect-the-development-environment)
before granting recurring access.

## Extend workspace analysis in a Symfony application

Start with `vendor/bin/symple intel capabilities --format=json`. The result lists source planes,
observer names, planner actions and each adapter's registration history. Use `intel impact <node>`
with `--buffers` to follow dependencies in unsaved files. Prepared graph operations continue to
read the Symfony snapshot.

An application or a Composer development package can implement
`Minspec\Symple\Contract\WorkspaceExtension`. Return the literal API version `1` from
`apiVersion()`. In `configure(AdapterRegistry $adapters, WorkspaceContext $context)`,
register a `FactSource`, `Observer` or `EditPlanner`. Select the class in the root application.

```json
{
    "extra": {
        "symple": {
            "extensions": ["App\\StorefrontExtension"],
            "disabled-adapters": ["observer:coverage_strength"]
        }
    }
}
```

Symple builds a new registry for each request. Built-ins load first. Selected extensions run in
array order, then the application's disabled IDs take effect.

- `register($adapter)` adds a unique `source:name`, `observer:name` or `planner:name`.
- `replace($id, $adapter)` replaces one active adapter before decoration. The port, name and
  source plane must match. Two replacements or overlapping planner actions fail the operation.
- `decorate($id, $wrap)` passes the active adapter to a callable. Return a wrapper with the same
  identity. Later wrappers run on the outside. `disable($id)` removes that adapter.
- Planners declare `actions()` and return a `PatchPlan`. Symple owns preview, conflict checks,
  acknowledgement and the journaled transaction. Observers without calibration controls cannot
  earn a passing calibration.

Selected extensions execute application PHP. Review the classes and use the application's own
`vendor/bin/symple`. Untrusted discovery lists pending classes without instantiating them.
Add `--trust-project-code` to workspace operations only after review. Mate takes
`trustProjectCode: true` and Serena uses the existing project authorization. A missing,
incompatible or untrusted extension blocks workspace execution, including a refactor preview.
This opt-in never grants permission to apply edits. An extension runs with the PHP process's
permissions and must keep observation and planning free of writes.

### Symfony services and decoration

For a standalone CLI, give the selected extension a public no-argument constructor. To inject
services in a Symfony development container, import the shared definitions and tag the service
with the selected class as its ID. For example, in `config/services_dev.yaml` use

```yaml
imports:
    - { resource: '../vendor/minspec/symple/config/symple.php' }

services:
    App\StorefrontExtension:
        tags: [{ name: symple.workspace_extension, id: 'App\StorefrontExtension' }]

    App\PreviewExtension:
        decorates: App\StorefrontExtension
        arguments: ['@.inner']
```

Inject `Minspec\Symple\Operations` into an application service. Symfony resolves the selected
service lazily through a tagged locator, including any native service decorators. Mate imports
the same definitions into its own container. Register host-specific services there through
`mate/config.php`. The standalone CLI and Serena do not boot the application kernel to discover
services. Put shared behavior in the selected extension. The [independent consumer fixture](https://github.com/minspec/symple/tree/main/dev/fixtures/workspace)
shows a storefront dependency, a planner veto and an application-only source replacement.

## Executables & Mate tools

- **CLI:** `vendor/bin/symple`, `vendor/bin/symple-mago`, `vendor/bin/symple-browser`
- **Mate tools:** `symple_project`, `symple_setup`, `symple_detach`, `symple_environment`, `symple_prepare`, `symple_graph`, `symple_docs`, `symple_ast`, `symple_intel`, `symple_refactor`, `symple_resolve_service`, `symple_tools`, `symple_browser_diagnostics`
- **Mate skills:** `symple-setup`, `symple-build`, `symple-verify` (installed as `mate-symple-*`)

See [OPERATIONS.md](OPERATIONS.md) for the full command reference and detachment workflow.

MIT licensed.
