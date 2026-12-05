<?php

declare(strict_types=1);

namespace Xormania\SymfonyDev\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Xormania\SymfonyDev\Config;

final class ConfigTest extends TestCase
{
    public function testDefaultsAreCollisionFreeAndAutoSetupIsOff(): void
    {
        $config = Config::fromComposer([]);
        self::assertSame('.symfony-dev', $config->stateDir);
        self::assertSame('symfony-dev-mago', $config->serverName);
        self::assertSame('mago.toml', $config->magoConfig);
        self::assertSame('packages/dev/symfony_dev', $config->profilerStem);
        self::assertSame('.symfony-dev/browser.mjs', $config->browserBridge);
        self::assertSame('var/symfony-dev/browser-diagnostics.json', $config->browserOutput);
        self::assertFalse($config->autoSetup);
        foreach (Config::ALL_MODULES as $module) {
            self::assertTrue($config->moduleEnabled($module), $module);
        }
        self::assertFalse($config->moduleEnabled('nonexistent'));
        self::assertSame('.symfony-dev/mcp.json', $config->localMcpPath());
        self::assertSame('.symfony-dev/README.md', $config->guidePath());
        self::assertSame('.symfony-dev/setup-ownership.json', $config->receiptPath());
        self::assertSame('.symfony-dev/.gitignore', $config->gitignorePath());
    }

    public function testEveryPathServerNameAndModuleIsConfigurable(): void
    {
        $config = Config::fromComposer([
            'extra' => [
                'symfony-dev' => [
                    'state-dir' => '.tooling/sf',
                    'server-name' => 'app-php-lsp',
                    'mago-config' => 'config/mago.toml',
                    'profiler-config' => 'packages/dev/custom_profiler',
                    'browser-bridge' => 'tests/e2e/browser.mjs',
                    'browser-output' => 'var/e2e/browser-diagnostics.json',
                    'auto-setup' => true,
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
        self::assertTrue($config->autoSetup);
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
            'auto_setup' => true,
            'modules' => [
                'mago' => true,
                'serena' => true,
                'browser' => false,
                'profiler' => false,
                'debug' => true,
                'maker' => true,
                'monolog' => true,
            ],
        ], $config->toArray());
    }

    public function testCustomStateDirDerivesDefaultBrowserBridgePath(): void
    {
        $config = Config::fromComposer([
            'extra' => ['symfony-dev' => ['state-dir' => '.custom/state']],
        ]);
        self::assertSame('.custom/state/browser.mjs', $config->browserBridge);
        self::assertSame('.custom/state/mcp.json', $config->localMcpPath());
        self::assertSame('.custom/state/setup-ownership.json', $config->receiptPath());
    }

    public static function invalidExtraConfigurations(): iterable
    {
        yield 'non-object extra.symfony-dev' => [['extra' => ['symfony-dev' => 'invalid']]];
        yield 'escaping state-dir' => [['extra' => ['symfony-dev' => ['state-dir' => '../escape']]]];
        yield 'absolute state-dir' => [['extra' => ['symfony-dev' => ['state-dir' => '/etc/sf']]]];
        yield 'empty mago-config' => [['extra' => ['symfony-dev' => ['mago-config' => '   ']]]];
        yield 'escaping browser-bridge' => [['extra' => ['symfony-dev' => ['browser-bridge' => '../bridge.mjs']]]];
        yield 'escaping browser-output' => [['extra' => ['symfony-dev' => ['browser-output' => '../browser-diagnostics.json']]]];
        yield 'escaping profiler-config' => [['extra' => ['symfony-dev' => ['profiler-config' => '../profiler']]]];
        yield 'invalid server-name characters' => [['extra' => ['symfony-dev' => ['server-name' => 'bad server!']]]];
        yield 'non-string server-name' => [['extra' => ['symfony-dev' => ['server-name' => 42]]]];
        yield 'non-boolean auto-setup string' => [['extra' => ['symfony-dev' => ['auto-setup' => 'true']]]];
        yield 'non-boolean auto-setup int' => [['extra' => ['symfony-dev' => ['auto-setup' => 1]]]];
        yield 'non-object modules' => [['extra' => ['symfony-dev' => ['modules' => 'mago']]]];
        yield 'unknown module name' => [['extra' => ['symfony-dev' => ['modules' => ['unknown' => true]]]]];
        yield 'non-boolean module value' => [['extra' => ['symfony-dev' => ['modules' => ['mago' => 'yes']]]]];
    }

    #[DataProvider('invalidExtraConfigurations')]
    public function testInvalidExtraConfigurationThrows(array $composer): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Config::fromComposer($composer);
    }
}
