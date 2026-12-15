# Symple

Symple is a standalone Composer plugin for developing Symfony applications. Install `minspec/symple`
as a development dependency to check PHP code against your compiled Symfony container, navigate
symbols with Serena and trace browser requests to their Symfony profiles.

Start with the command line. You can also expose the tools through Symfony AI Mate or connect an
MCP client. [Onboarding](https://minspec.github.io/symple/onboarding/) walks through a real
controller and browser visit. The [operations guide](OPERATIONS.md) covers individual commands.

## Install

Use PHP `>=8.4` and Composer `^2.8.2` in the application's runtime with Symfony 7.4 or 8.x.
Run these commands from the root of a fresh Symfony Flex project. This sequence was tested
on the Symfony 7.4 skeleton.

Flex can enable TwigBundle and MonologBundle in every environment. Install them as runtime requirements
first so that production cache clearing can load both bundles. In an existing app, check `config/bundles.php`
and keep compatible runtime requirements. Only the four named Mate packages allow beta releases here.

Review both plugins before continuing. Approving `minspec/symple` and `symfony/ai-mate-composer-plugin`
allows them to execute code during Composer operations. Continue only if you trust both.

<!-- BEGIN SYMPLE INSTALL -->

```sh
composer require symfony/twig-bundle symfony/monolog-bundle &&
composer config allow-plugins.minspec/symple true &&
composer config allow-plugins.symfony/ai-mate-composer-plugin true &&
composer require --dev 'minspec/symple:^0.2.1' 'symfony/ai-mate:^1.0@beta' 'symfony/ai-mate-composer-plugin:^1.0@beta' 'symfony/ai-monolog-mate-extension:^1.0@beta' 'symfony/ai-symfony-mate-extension:^1.0@beta'
```

<!-- END SYMPLE INSTALL -->

### Inspect the application and preview setup

Review the Composer and Flex changes. Run these commands from the application's root in its PHP
runtime. Confirm that `data.root` points to the intended checkout and review the files in the setup plan.

```sh
vendor/bin/symple inspect --format=json
vendor/bin/symple environment --format=json
vendor/bin/symple setup --format=json
```

Automatic setup is off by default. To register an MCP client, [choose the client](#configure-any-mcp-client-without-collisions)
before applying setup. With native PHP, accept the default plan with
`vendor/bin/symple setup --apply --format=json`. For **Symfony Docker**, first preview setup from
the host so the MCP binding uses the checkout path your client can see. Add `--apply` to the same
command after review. This example assumes the PHP service is named `php` and mounts the app at `/app`.

```sh
docker compose exec -T php vendor/bin/symple setup --project-root=/app --host-project-root="$PWD" --format=json
```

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

### Optional Mate discovery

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

Review changes to `AGENTS.md`, `CLAUDE.md` and installed skills. Subsequent Composer installs
can refresh discovery. Skip initialization if Mate is already configured. If initialization changed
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
            "auto-setup": false,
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

## Executables & Mate tools

- **CLI:** `vendor/bin/symple`, `vendor/bin/symple-mago`, `vendor/bin/symple-browser`
- **Mate tools:** `symple_project`, `symple_setup`, `symple_detach`, `symple_environment`, `symple_prepare`, `symple_tools`, `symple_browser_diagnostics`
- **Mate skills:** `symple-setup`, `symple-build`, `symple-verify` (installed as `mate-symple-*`)

See [OPERATIONS.md](OPERATIONS.md) for the full command reference and detachment workflow.

MIT licensed.
