# `minspec/symple`

Configurable Symfony AI and development tooling package: Mago static analysis, compiled Symfony container wiring, Serena MCP/LSP provider, headless browser & Playwright diagnostics with Symfony profiler correlation, and Maker/Monolog/Mate workflows.

This package is **independent of UXor** and works in any Symfony application. Every directory, config filename, MCP server key, and module is configurable via `extra.symple` in `composer.json` to avoid namespace and filesystem collisions.

## Install

Requires PHP `>=8.4` and Composer `^2.8.2`.

```sh
composer config minimum-stability 'beta'
composer config prefer-stable true
composer config 'allow-plugins.minspec/symple' true
composer config 'allow-plugins.symfony/ai-mate-composer-plugin' true
composer require --dev 'minspec/symple:^0.2'
```

Running `composer install --no-dev` omits dev packages and binaries from `vendor/`, while `config.allow-plugins` and stability settings remain in `composer.json`.

By default, `auto-setup` is `false` — installing the package does **not** write project configuration files or initialize Symfony AI Mate until you opt in:

```sh
vendor/bin/symple setup --format=json
vendor/bin/symple setup --apply --format=json
```

To initialize Symfony AI Mate tools on a fresh checkout, run `vendor/bin/mate init` and `vendor/bin/mate discover --composer` (or set `extra.symple.auto-setup` to `true`).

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
