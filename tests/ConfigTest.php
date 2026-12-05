<?php

declare(strict_types=1);

namespace Xormania\PhpXor\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Xormania\PhpXor\Config;

final class ConfigTest extends TestCase
{
    public function testDefaultsAreCollisionFreeAndAutoSetupIsOff(): void
    {
        $config = Config::fromComposer([]);
        self::assertSame('.php-xor', $config->stateDir);
        self::assertSame('php-xor-mago', $config->serverName);
        self::assertSame('mago.toml', $config->magoConfig);
        self::assertSame('packages/dev/php_xor', $config->profilerStem);
        self::assertSame('.php-xor/browser.mjs', $config->browserBridge);
        self::assertSame('var/php-xor/browser-diagnostics.json', $config->browserOutput);
        self::assertFalse($config->autoSetup);
        foreach (Config::ALL_MODULES as $module) {
            self::assertTrue($config->moduleEnabled($module), $module);
        }
        self::assertFalse($config->moduleEnabled('nonexistent'));
        self::assertSame('.php-xor/mcp.json', $config->localMcpPath());
        self::assertSame('.php-xor/README.md', $config->guidePath());
        self::assertSame('.php-xor/setup-ownership.json', $config->receiptPath());
        self::assertSame('.php-xor/.gitignore', $config->gitignorePath());
    }

    public function testEveryPathServerNameAndModuleIsConfigurable(): void
    {
        $config = Config::fromComposer([
            'extra' => [
                'php-xor' => [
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
            'extra' => ['php-xor' => ['state-dir' => '.custom/state']],
        ]);
        self::assertSame('.custom/state/browser.mjs', $config->browserBridge);
        self::assertSame('.custom/state/mcp.json', $config->localMcpPath());
        self::assertSame('.custom/state/setup-ownership.json', $config->receiptPath());
    }

    public static function invalidExtraConfigurations(): iterable
    {
        yield 'non-object extra.php-xor' => [['extra' => ['php-xor' => 'invalid']]];
        yield 'escaping state-dir' => [['extra' => ['php-xor' => ['state-dir' => '../escape']]]];
        yield 'absolute state-dir' => [['extra' => ['php-xor' => ['state-dir' => '/etc/sf']]]];
        yield 'empty mago-config' => [['extra' => ['php-xor' => ['mago-config' => '   ']]]];
        yield 'escaping browser-bridge' => [['extra' => ['php-xor' => ['browser-bridge' => '../bridge.mjs']]]];
        yield 'escaping browser-output' => [['extra' => ['php-xor' => ['browser-output' => '../browser-diagnostics.json']]]];
        yield 'escaping profiler-config' => [['extra' => ['php-xor' => ['profiler-config' => '../profiler']]]];
        yield 'invalid server-name characters' => [['extra' => ['php-xor' => ['server-name' => 'bad server!']]]];
        yield 'non-string server-name' => [['extra' => ['php-xor' => ['server-name' => 42]]]];
        yield 'non-boolean auto-setup string' => [['extra' => ['php-xor' => ['auto-setup' => 'true']]]];
        yield 'non-boolean auto-setup int' => [['extra' => ['php-xor' => ['auto-setup' => 1]]]];
        yield 'non-object modules' => [['extra' => ['php-xor' => ['modules' => 'mago']]]];
        yield 'unknown module name' => [['extra' => ['php-xor' => ['modules' => ['unknown' => true]]]]];
        yield 'non-boolean module value' => [['extra' => ['php-xor' => ['modules' => ['mago' => 'yes']]]]];
    }

    #[DataProvider('invalidExtraConfigurations')]
    public function testInvalidExtraConfigurationThrows(array $composer): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Config::fromComposer($composer);
    }
}
