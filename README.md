# `minspec/symple`

Configurable Symfony AI and development tooling package: Mago static analysis, compiled Symfony container wiring, Serena MCP/LSP provider, headless browser & Playwright diagnostics with Symfony profiler correlation, and Maker/Monolog/Mate workflows.

This package is **independent of UXor** and works in any Symfony application. Every directory, config filename, MCP server key, and module is configurable via `extra.symple` in `composer.json` to avoid namespace and filesystem collisions.

## Install

Use PHP `>=8.4` and Composer `^2.8.2` in the application's runtime. Run these commands from the root
of a fresh Symfony Flex project. This sequence was tested on the Symfony 7.4 skeleton.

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

Review the changes to the Composer files, Flex recipes and bundle registrations.
With `extra.symple.auto-setup` off by default, Symple waits for you to apply its own setup plan.
Preview the proposed files first.

```sh
vendor/bin/symple setup --format=json
```

To accept the plan, run `vendor/bin/symple setup --apply --format=json`.

If your project maintains its own root instructions, follow the
[Mate setup for existing projects](https://minspec.github.io/symple/onboarding/#discover-mate-tools-without-changing-root-instructions)
before initialization. For default Mate setup, run `vendor/bin/mate init` and
`vendor/bin/mate discover --composer`. Review changes to `AGENTS.md`, `CLAUDE.md` and installed skills.
Subsequent Composer installs can refresh discovery.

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

Customize paths, MCP server key, auto-setup behavior, and enabled modules in your application's `composer.json`:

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

Existing sibling MCP servers and customized files are always preserved.

## Executables & Mate tools

- **CLI:** `vendor/bin/symple`, `vendor/bin/symple-mago`, `vendor/bin/symple-browser`
- **Mate tools:** `symple_project`, `symple_setup`, `symple_detach`, `symple_environment`, `symple_prepare`, `symple_tools`, `symple_browser_diagnostics`
- **Mate skills:** `symple-setup`, `symple-build`, `symple-verify` (installed as `mate-symple-*`)

See [OPERATIONS.md](OPERATIONS.md) for the full command reference and detachment workflow.

MIT licensed.
