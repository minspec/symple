# `xormania/symfony-dev`

Configurable Symfony AI and development tooling package: Mago static analysis, compiled Symfony container wiring, Serena MCP/LSP provider, headless browser & Playwright diagnostics with Symfony profiler correlation, and Maker/Monolog/Mate workflows.

This package is **independent of UXor** and works in any Symfony application. Every directory, config filename, MCP server key, and module is configurable via `extra.symfony-dev` in `composer.json` to avoid namespace and filesystem collisions.

## Install

Requires PHP `>=8.4` and Composer `^2.8.2`.

```sh
composer config minimum-stability 'beta'
composer config prefer-stable true
composer config 'allow-plugins.xormania/symfony-dev' true
composer config 'allow-plugins.symfony/ai-mate-composer-plugin' true
composer require --dev 'xormania/symfony-dev:^0.1'
```

By default, `auto-setup` is `false` — installing the package does **not** write project configuration files or initialize Symfony AI Mate until you opt in:

```sh
vendor/bin/symfony-dev setup --format=json
vendor/bin/symfony-dev setup --apply --format=json
```

To initialize Symfony AI Mate tools on a fresh checkout, run `vendor/bin/mate init` and `vendor/bin/mate discover --composer` (or set `extra.symfony-dev.auto-setup` to `true`).

## Configure (`extra.symfony-dev`)

Customize paths, MCP server key, auto-setup behavior, and enabled modules in your application's `composer.json`:

```json
{
    "extra": {
        "symfony-dev": {
            "state-dir": ".symfony-dev",
            "server-name": "symfony-dev-mago",
            "mago-config": "mago.toml",
            "profiler-config": "packages/dev/symfony_dev",
            "browser-bridge": ".symfony-dev/browser.mjs",
            "browser-output": "var/symfony-dev/browser-diagnostics.json",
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
vendor/bin/symfony-dev setup --client=custom --mcp-file=.cursor/mcp.json --server-name=app-mago --format=json
vendor/bin/symfony-dev setup --client=custom --mcp-file=.cursor/mcp.json --server-name=app-mago --apply --format=json
```

Existing sibling MCP servers and customized files are always preserved.

## Executables & Mate tools

- **CLI:** `vendor/bin/symfony-dev`, `vendor/bin/symfony-dev-mago`, `vendor/bin/symfony-dev-browser`
- **Mate tools:** `symfony_dev_project`, `symfony_dev_setup`, `symfony_dev_detach`, `symfony_dev_environment`, `symfony_dev_prepare`, `symfony_dev_tools`, `symfony_dev_browser_diagnostics`
- **Mate skills:** `symfony-dev-setup`, `symfony-dev-build`, `symfony-dev-verify` (installed as `mate-symfony-dev-*`)

See [OPERATIONS.md](OPERATIONS.md) for the full command reference and detachment workflow.

MIT licensed.
