<?php

declare(strict_types=1);

namespace Minspec\Symple\Tools;

use Minspec\Symple\Config;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Process\Process;

/** Consumer configuration for the same checkout whose command definitions and provider launcher we ship. */
final class ConfigurationGuide
{
    public static function render(InputDefinition $setup, string $launcher, array $composer): string
    {
        $requirements = [];
        foreach ($composer['require'] as $name => $constraint) {
            // A Composer OR constraint includes literal pipes inside the Markdown table cell.
            $requirements[] = '| `'.$name.'` | `'.str_replace('|', '\|', $constraint).'` |';
        }
        $binaries = array_map(static fn (string $path): string => '`'.basename($path).'`', $composer['bin']);

        $defaults = [];
        foreach ($setup->getOptions() as $option) {
            $value = $option->getDefault();
            $default = match (true) {
                'project-root' === $option->getName() && getcwd() === $value => 'Current working directory',
                '' === $value => 'Empty string',
                is_string($value) => '`'.$value.'`',
                default => '`'.json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).'`',
            };
            $defaults[] = '| `--'.$option->getName().'` | '.$default.' |';
        }

        $defaultConfig = new Config();
        $extraOptions = [];
        foreach ([
            'state-dir' => [$defaultConfig->stateDir, 'Project-relative state directory for MCP bindings, browser bridge, Mago wiring, and ownership receipts'],
            'server-name' => [$defaultConfig->serverName, 'Default MCP server key in generated client configuration'],
            'mago-config' => [$defaultConfig->magoConfig, 'Project-relative root Mago configuration file'],
            'profiler-config' => [$defaultConfig->profilerStem, 'Config path stem under the Symfony config directory for fallback dev profiler settings'],
            'browser-bridge' => [$defaultConfig->browserBridge, 'Project-relative Playwright diagnostic bridge module'],
            'browser-output' => [$defaultConfig->browserOutput, 'Default project-relative output path for headless browser diagnostics'],
            'auto-setup' => [$defaultConfig->autoSetup, 'Configure the project and initialize and discover Mate on development installs and updates. Set to false for manual setup.'],
            'allow-regex-search' => [$defaultConfig->allowRegexSearch, 'Keep Serena regex search/bulk-replace APIs (`fs.search_for_pattern`, `edit.replace_in_files`) disabled by default in favor of graph, AST, and docs facades; set to true to re-enable them.'],
            'extensions' => ['[]', 'Ordered Composer class names implementing WorkspaceExtension. Only explicitly trusted workspace operations load them.'],
            'disabled-adapters' => ['[]', 'Adapter IDs disabled after extensions run, for example `observer:coverage_strength`.'],
            'modules' => [implode(', ', Config::ALL_MODULES), 'Map of module names to booleans (all enabled by default)'],
        ] as $key => [$value, $description]) {
            $rendered = is_string($value)
                ? '`'.$value.'`'
                : '`'.json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).'`';
            $extraOptions[] = '| `'.$key.'` | '.$rendered.' | '.$description.' |';
        }

        $paths = [];
        foreach ([
            'Mago source paths and exclusions' => $defaultConfig->magoConfig,
            'Mago configuration for Symfony wiring' => $defaultConfig->preparationPaths()['config'],
            'MCP server definitions for manual client setup' => $defaultConfig->localMcpPath(),
            'Claude MCP configuration' => '.mcp.json',
            'Codex MCP configuration' => '.codex/config.toml',
            'Playwright browser diagnostics bridge' => $defaultConfig->browserBridge,
            'Development profiler configuration supplied by symple' => 'config/'.$defaultConfig->profilerStem.'.php',
        ] as $label => $path) {
            $paths[] = '| '.$label.' | `'.$path.'` |';
        }

        $providers = [];
        foreach (['cli' => 'Mago CLI', 'serena' => 'Serena'] as $provider => $label) {
            // "image" only prints the selection. Remove the caller's override so generation always reports shipped defaults.
            $result = new Process(['sh', $launcher, 'image', $provider], env: ['SYMPLE_MAGO_IMAGE' => false]);
            $image = trim($result->mustRun()->getOutput());
            if ('' === $image || false !== strpbrk($image, "\r\n|`")) {
                throw new \RuntimeException('Invalid default image from the '.$provider.' launcher.');
            }
            $providers[] = '| '.$label.' | `'.$image.'` |';
        }

        return sprintf(<<<'MARKDOWN'
            # Composer package configuration

            ## Composer installation

            **To opt out of automatic setup**, run `composer config --json extra.symple.auto-setup false` in the application before installing or upgrading.
            Otherwise development installs and updates can create Symple configuration and initialize Mate. Discovery can change skills and project instructions.

            Follow the [installation guide](../README.md#install) for Symfony development builds, runtime bundles and plugin decisions.
            Install Symple as a development dependency. A clean `composer install --no-dev` must still load every bundle enabled in production.

            | Direct requirement | Constraint |
            | --- | --- |
            %s

            `minspec/symple` declares the executables %s. Composer exposes them in your application's binary directory, normally `vendor/bin`.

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
            %s

            ## Setup defaults

            | Setup option | Default when omitted |
            | --- | --- |
            %s

            Set `--host-project-root` to the absolute checkout path on the MCP host when that path differs from the one used by application PHP.
            See [setup options and permissions](../OPERATIONS.md#setup) before saving permission for future Serena connections.

            ## Application files

            Paths are relative to the selected application and reflect default `extra.symple` settings and the default Symfony config directory. Your setup plan shows the exact paths for your application and client.

            | Setting | Application path |
            | --- | --- |
            %s

            An application's existing `framework.profiler` settings take precedence. With `symple`'s fallback configuration, set `PROFILER_COLLECT=1` on the local Symfony server to collect profiles during a diagnostic run. See [browser diagnostics](../OPERATIONS.md#browser-diagnostics).

            ## Provider images

            The launcher uses these local image tags by default. Set `SYMPLE_MAGO_IMAGE` on the Docker host to select a compatible custom image for both providers.

            | Provider | Default image |
            | --- | --- |
            %s

            Run `vendor/bin/symple-mago image cli` or `vendor/bin/symple-mago image serena` to see the selection on your host.
            See [provider preparation](../OPERATIONS.md#prepare-the-providers-on-the-docker-host) to build or pull it.

            MARKDOWN,
            implode("\n", $requirements),
            implode(', ', $binaries),
            implode("\n", $extraOptions),
            implode("\n", $defaults),
            implode("\n", $paths),
            implode("\n", $providers),
        );
    }
}
