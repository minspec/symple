# `xormania/php-xor`

Configurable Symfony AI and development tooling package: Mago static analysis, compiled Symfony container wiring, Serena MCP/LSP provider, headless browser & Playwright diagnostics with Symfony profiler correlation, and Maker/Monolog/Mate workflows.

This package is **independent of UXor** and works in any Symfony application. Every directory, config filename, MCP server key, and module is configurable via `extra.php-xor` in `composer.json` to avoid namespace and filesystem collisions.

## Install

Requires PHP `>=8.4` and Composer `^2.8.2`.

```sh
composer config minimum-stability 'beta'
composer config prefer-stable true
composer config 'allow-plugins.xormania/php-xor' true
composer config 'allow-plugins.symfony/ai-mate-composer-plugin' true
composer require --dev 'xormania/php-xor:^0.1'
```

By default, `auto-setup` is `false` — installing the package does **not** write project configuration files or initialize Symfony AI Mate until you opt in:

```sh
vendor/bin/php-xor setup --format=json
vendor/bin/php-xor setup --apply --format=json
```

To initialize Symfony AI Mate tools on a fresh checkout, run `vendor/bin/mate init` and `vendor/bin/mate discover --composer` (or set `extra.php-xor.auto-setup` to `true`).

## Configure (`extra.php-xor`)

Customize paths, MCP server key, auto-setup behavior, and enabled modules in your application's `composer.json`:

```json
{
    "extra": {
        "php-xor": {
            "state-dir": ".php-xor",
            "server-name": "php-xor-mago",
            "mago-config": "mago.toml",
            "profiler-config": "packages/dev/php_xor",
            "browser-bridge": ".php-xor/browser.mjs",
            "browser-output": "var/php-xor/browser-diagnostics.json",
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
vendor/bin/php-xor setup --client=custom --mcp-file=.cursor/mcp.json --server-name=app-mago --format=json
vendor/bin/php-xor setup --client=custom --mcp-file=.cursor/mcp.json --server-name=app-mago --apply --format=json
```

Existing sibling MCP servers and customized files are always preserved.

## Executables & Mate tools

- **CLI:** `vendor/bin/php-xor`, `vendor/bin/php-xor-mago`, `vendor/bin/php-xor-browser`
- **Mate tools:** `php_xor_project`, `php_xor_setup`, `php_xor_detach`, `php_xor_environment`, `php_xor_prepare`, `php_xor_tools`, `php_xor_browser_diagnostics`
- **Mate skills:** `php-xor-setup`, `php-xor-build`, `php-xor-verify` (installed as `mate-php-xor-*`)

See [OPERATIONS.md](OPERATIONS.md) for the full command reference and detachment workflow.

MIT licensed.
