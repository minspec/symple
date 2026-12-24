<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testDefaultsAreCollisionFreeAndAutoSetupIsOn(): void
    {
        $config = Config::fromComposer([]);
        self::assertSame('.symple', $config->stateDir);
        self::assertSame('symple-mago', $config->serverName);
        self::assertSame('mago.toml', $config->magoConfig);
        self::assertSame('packages/dev/symple', $config->profilerStem);
        self::assertSame('.symple/browser.mjs', $config->browserBridge);
        self::assertSame('var/symple/browser-diagnostics.json', $config->browserOutput);
        self::assertTrue($config->autoSetup);
        self::assertFalse($config->allowRegexSearch);
        self::assertSame((new Config())->toArray(), $config->toArray());
        foreach (Config::ALL_MODULES as $module) {
            self::assertTrue($config->moduleEnabled($module), $module);
        }
        self::assertFalse($config->moduleEnabled('nonexistent'));
        self::assertSame('.symple/mcp.json', $config->localMcpPath());
        self::assertSame('.symple/README.md', $config->guidePath());
        self::assertSame('.symple/setup-ownership.json', $config->receiptPath());
        self::assertSame('.symple/.gitignore', $config->gitignorePath());
    }

    public function testEveryPathServerNameAndModuleIsConfigurable(): void
    {
        $config = Config::fromComposer([
            'extra' => [
                'symple' => [
                    'state-dir' => '.tooling/sf',
                    'server-name' => 'app-php-lsp',
                    'mago-config' => 'config/mago.toml',
                    'profiler-config' => 'packages/dev/custom_profiler',
                    'browser-bridge' => 'tests/e2e/browser.mjs',
                    'browser-output' => 'var/e2e/browser-diagnostics.json',
                    'auto-setup' => false,
                    'allow-regex-search' => true,
                    'extensions' => ['Shop\\Rules'],
                    'disabled-adapters' => ['observer:coverage_strength'],
                    'modules' => [
                        'browser' => false,
                        'profiler' => false,
                    ],
                ],
            ],
        ]);
        self::assertSame('.tooling/sf', $config->stateDir);
        self::assertSame('app-php-lsp', $config->serverName);
        self::assertSame('config/mago.toml', $config->magoConfig);
        self::assertSame('packages/dev/custom_profiler', $config->profilerStem);
        self::assertSame('tests/e2e/browser.mjs', $config->browserBridge);
        self::assertSame('var/e2e/browser-diagnostics.json', $config->browserOutput);
        self::assertFalse($config->autoSetup);
        self::assertTrue($config->allowRegexSearch);
        self::assertFalse($config->moduleEnabled('browser'));
        self::assertFalse($config->moduleEnabled('profiler'));
        self::assertTrue($config->moduleEnabled('mago'));
        self::assertSame('.tooling/sf/mcp.json', $config->localMcpPath());
        self::assertSame('.tooling/sf/mago/config.toml', $config->preparationPaths()['config']);
        self::assertSame([
            'state_dir' => '.tooling/sf',
            'server_name' => 'app-php-lsp',
            'mago_config' => 'config/mago.toml',
            'profiler_config' => 'packages/dev/custom_profiler',
            'browser_bridge' => 'tests/e2e/browser.mjs',
            'browser_output' => 'var/e2e/browser-diagnostics.json',
            'auto_setup' => false,
            'allow_regex_search' => true,
            'modules' => [
                'mago' => true,
                'serena' => true,
                'browser' => false,
                'profiler' => false,
                'debug' => true,
                'maker' => true,
                'monolog' => true,
            ],
            'extensions' => ['Shop\\Rules'],
            'disabled_adapters' => ['observer:coverage_strength'],
        ], $config->toArray());
    }

    public function testCustomStateDirDerivesDefaultBrowserBridgePath(): void
    {
        $config = Config::fromComposer([
            'extra' => ['symple' => ['state-dir' => '.custom/state']],
        ]);
        self::assertSame('.custom/state/browser.mjs', $config->browserBridge);
        self::assertSame('.custom/state/mcp.json', $config->localMcpPath());
        self::assertSame('.custom/state/setup-ownership.json', $config->receiptPath());
        self::assertTrue($config->autoSetup);
    }

    public static function invalidExtraConfigurations(): iterable
    {
        yield 'non-object extra.symple' => [['extra' => ['symple' => 'invalid']]];
        yield 'escaping state-dir' => [['extra' => ['symple' => ['state-dir' => '../escape']]]];
        yield 'absolute state-dir' => [['extra' => ['symple' => ['state-dir' => '/etc/sf']]]];
        yield 'empty mago-config' => [['extra' => ['symple' => ['mago-config' => '   ']]]];
        yield 'escaping browser-bridge' => [['extra' => ['symple' => ['browser-bridge' => '../bridge.mjs']]]];
        yield 'escaping browser-output' => [['extra' => ['symple' => ['browser-output' => '../browser-diagnostics.json']]]];
        yield 'escaping profiler-config' => [['extra' => ['symple' => ['profiler-config' => '../profiler']]]];
        yield 'invalid server-name characters' => [['extra' => ['symple' => ['server-name' => 'bad server!']]]];
        yield 'non-string server-name' => [['extra' => ['symple' => ['server-name' => 42]]]];
        yield 'non-boolean auto-setup string' => [['extra' => ['symple' => ['auto-setup' => 'true']]]];
        yield 'non-boolean auto-setup int' => [['extra' => ['symple' => ['auto-setup' => 1]]]];
        yield 'non-boolean auto-setup null' => [['extra' => ['symple' => ['auto-setup' => null]]]];
        yield 'non-boolean allow-regex-search' => [['extra' => ['symple' => ['allow-regex-search' => 'yes']]]];
        yield 'non-object modules' => [['extra' => ['symple' => ['modules' => 'mago']]]];
        yield 'duplicate extension' => [['extra' => ['symple' => ['extensions' => ['Shop\\Rules', 'Shop\\Rules']]]]];
        yield 'invalid disable list' => [['extra' => ['symple' => ['disabled-adapters' => false]]]];
        yield 'unknown module name' => [['extra' => ['symple' => ['modules' => ['unknown' => true]]]]];
        yield 'non-boolean module value' => [['extra' => ['symple' => ['modules' => ['mago' => 'yes']]]]];
    }

    #[DataProvider('invalidExtraConfigurations')]
    public function testInvalidExtraConfigurationThrows(array $composer): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Config::fromComposer($composer);
    }
}
