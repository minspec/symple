<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Composer\Factory;
use Composer\IO\NullIO;
use Composer\Script\ScriptEvents;
use Minspec\Symple\Composer\MateVendorLink;
use Minspec\Symple\Composer\Plugin;
use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Verifies Composer Plugin auto-setup opt-out/retry/detach lifecycle AND the
 * full MateVendorLink relocated-vendor symlink ownership & 6-way collision matrix.
 */
final class ComposerPluginTest extends TestCase
{
    private TempWorkspace $workspace;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-plugin', 'application with spaces');
        $canary = '<?php file_put_contents('.var_export($this->workspace->path('application-executed'), true).', "executed");';
        $this->workspace->writeFiles([
            'src/Custom.php' => '<?php namespace App; final class Custom {}',
            'templates/example.html.twig' => '<span>{{ value }}</span>',
            'vendor/autoload.php' => $canary,
            'vendor/composer/installed.php' => $canary,
            'bin/console' => $canary,
            'AGENTS.md' => "# Application guidance\n\nKeep this application's decisions.\n",
            'CLAUDE.md' => "# Claude instructions\n",
        ])->writeJson('composer.json', [
            'name' => 'example/consumer',
            'require' => ['php' => '>=8.6.1', 'symfony/framework-bundle' => '8.3.*@dev'],
            'require-dev' => ['minspec/symple' => '^0.2'],
        ])->writeInstalledPackages([
            'symfony/framework-bundle' => '8.3.x-dev',
            'minspec/symple' => '0.2.0',
            'symfony/ai-mate' => '1.0.0-BETA1',
        ]);
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public static function skippedBootstrap(): iterable
    {
        yield 'explicit opt-out on fresh install' => [false, true, false];
        yield 'explicit opt-out with Mate already configured' => [false, true, true];
        yield 'production install with defaults' => [null, false, false];
        yield 'production update with automatic setup enabled' => [true, false, true];
    }

    #[DataProvider('skippedBootstrap')]
    public function testComposerSkipsBootstrapAndDiscovery(?bool $autoSetup, bool $dev, bool $initialized): void
    {
        if (null !== $autoSetup) {
            $manifest = json_decode((string) file_get_contents($this->workspace->path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
            $manifest['extra']['symple']['auto-setup'] = $autoSetup;
            $this->workspace->writeJson('composer.json', $manifest);
        }
        $this->workspace->writeFiles([
            'vendor/minspec/symple/.keep' => '',
            // The isolated Mate process enters through Composer's ClassLoader.
            // Leave a visible receipt if invoked, even in this minimal vendor tree.
            'vendor/composer/ClassLoader.php' => '<?php file_put_contents('.var_export($this->workspace->path('mate-invoked'), true).', "invoked"); exit(0);',
            'vendor/symfony/ai-mate/bin/mate' => "#!/usr/bin/env php\n<?php exit(0);\n",
            'vendor/bin/mate' => "#!/usr/bin/env php\n<?php exit(0);\n",
        ]);
        if ($initialized) {
            $this->workspace->writeFiles([
                'mate/config.php' => "<?php return [];\n",
                'mate/extensions.php' => "<?php return [];\n",
            ]);
        }

        $before = $this->workspace->snapshot($this->workspace->root);
        $this->dispatchComposerLifecycle($dev, $initialized ? ScriptEvents::POST_UPDATE_CMD : ScriptEvents::POST_INSTALL_CMD);

        self::assertSame($before, $this->workspace->snapshot($this->workspace->root));
        self::assertFileDoesNotExist($this->workspace->path('.symple/browser.mjs'));
        self::assertFileDoesNotExist($this->workspace->path('mago.toml'));
        self::assertFileDoesNotExist($this->workspace->path('application-executed'));
    }

    public function testComposerRetriesUnfinishedBootstrapAndPreservesExplicitDetach(): void
    {
        $this->workspace->writeFiles([
            'vendor/minspec/symple/.keep' => '',
            'vendor/bin/mate' => "<?php exit(0);\n",
            'mate/config.php' => "<?php return [];\n",
            'mate/extensions.php' => "<?php return [];\n",
        ]);

        $this->dispatchComposerLifecycle(true, ScriptEvents::POST_INSTALL_CMD);
        self::assertFileExists($this->workspace->path('.symple/browser.mjs'));
        self::assertFileExists($this->workspace->path('mago.toml'));
        self::assertFileDoesNotExist($this->workspace->path('application-executed'));
        self::assertSame("# Application guidance\n\nKeep this application's decisions.\n", file_get_contents($this->workspace->path('AGENTS.md')));

        $binding = json_decode((string) file_get_contents($this->workspace->path('.symple/mcp.json')), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotContains('--trust-project-code', $binding['mcpServers']['symple-mago']['args']);
        self::assertNotContains('--write', $binding['mcpServers']['symple-mago']['args']);

        $installed = $this->workspace->snapshot($this->workspace->root);
        $this->dispatchComposerLifecycle(true, ScriptEvents::POST_INSTALL_CMD);
        self::assertSame($installed, $this->workspace->snapshot($this->workspace->root));

        $driver = new SurfaceDriver($this->workspace->root);
        [$code] = $driver->cli('detach', ['--apply' => true]);
        self::assertSame(0, $code);
        $detached = $this->workspace->snapshot($this->workspace->root);
        $this->dispatchComposerLifecycle(true, ScriptEvents::POST_INSTALL_CMD);
        self::assertSame($detached, $this->workspace->snapshot($this->workspace->root));
    }

    public function testMateVendorLinkCreatesRestoresAndDetachesOwnedRelocatedLink(): void
    {
        $relocated = TempWorkspace::create('symple-vendor-link');
        try {
            $relocated->write('dependencies/php/sentinel.txt', "keep\n");
            self::assertFalse(MateVendorLink::available($relocated->root, 'dependencies/php'));

            self::assertNull(MateVendorLink::connect($relocated->root, 'dependencies/php'));
            self::assertTrue(MateVendorLink::available($relocated->root, 'dependencies/php'));
            self::assertTrue(is_link($relocated->path('vendor')));
            self::assertFileExists($relocated->path('.symple/mate-vendor-link.json'));
            self::assertTrue(is_link($relocated->path('.symple/mate-vendor-link.id')));

            // Removing the symlink while ownership record survives -> connect() restores it cleanly.
            unlink($relocated->path('vendor'));
            self::assertNull(MateVendorLink::connect($relocated->root, 'dependencies/php'));
            self::assertTrue(MateVendorLink::available($relocated->root, 'dependencies/php'));

            // Preview detach leaves symlink intact; apply removes ONLY owned symlink & records.
            $preview = MateVendorLink::detachment($relocated->root, apply: false);
            self::assertNull($preview['note']);
            self::assertContains('vendor', array_column($preview['files'], 'path'));
            self::assertTrue(is_link($relocated->path('vendor')));

            $applied = MateVendorLink::detachment($relocated->root, apply: true);
            self::assertNull($applied['note']);
            self::assertFalse(file_exists($relocated->path('vendor')) || is_link($relocated->path('vendor')));
            self::assertSame("keep\n", file_get_contents($relocated->path('dependencies/php/sentinel.txt')));
        } finally {
            $relocated->cleanup();
        }
    }

    public static function vendorCollisionCases(): iterable
    {
        yield 'existing directory' => ['directory', true];
        yield 'dangling symlink' => ['dangling', true];
        yield 'foreign symlink' => ['foreign', true];
        yield 'equivalent user symlink' => ['equivalent', false];
        yield 'replaced symlink to foreign target' => ['replacement', false];
        yield 'replaced symlink to same target (different inode)' => ['same-target-replacement', false];
    }

    #[DataProvider('vendorCollisionCases')]
    public function testMateVendorLinkPreservesAllSixCollisionTypes(string $collision, bool $expectsConnectWarning): void
    {
        $ws = TempWorkspace::create('symple-collision-'.$collision);
        try {
            $ws->write('dependencies/php/installed.txt', 'ok');
            $ws->write('consumer-owned/keep.txt', 'application data');
            $alias = $ws->path('vendor');
            $markerPath = $ws->path('consumer-owned/keep.txt');

            if ('directory' === $collision) {
                $ws->write('vendor/keep.txt', 'application data');
                $markerPath = $ws->path('vendor/keep.txt');
            } elseif ('dangling' === $collision) {
                symlink('does-not-exist', $alias);
            } elseif ('foreign' === $collision) {
                symlink('consumer-owned', $alias);
            } elseif ('equivalent' === $collision) {
                symlink('dependencies/php', $alias);
            }

            $beforeStat = file_exists($alias) || is_link($alias) ? lstat($alias) : null;
            $note = MateVendorLink::connect($ws->root, 'dependencies/php');

            if ($expectsConnectWarning) {
                self::assertIsString($note);
                self::assertStringContainsString('preserved', strtolower($note));
            } else {
                self::assertNull($note);
            }

            if (in_array($collision, ['replacement', 'same-target-replacement'], true)) {
                self::assertTrue(is_link($alias));
                rename($alias, $ws->path('prior-link'));
                symlink('replacement' === $collision ? 'consumer-owned' : 'dependencies/php', $alias);
                $beforeStat = lstat($alias);
            } else {
                $afterConnectStat = lstat($alias);
                self::assertSame([$beforeStat['dev'], $beforeStat['ino']], [$afterConnectStat['dev'], $afterConnectStat['ino']]);
            }

            // Detach MUST preserve the non-owned/replaced vendor path and its contents!
            $detach = MateVendorLink::detachment($ws->root, apply: true);
            if (in_array($collision, ['replacement', 'same-target-replacement'], true)) {
                self::assertIsString($detach['note']);
                self::assertStringContainsString('preserved', strtolower($detach['note']));
            }
            $afterDetachStat = lstat($alias);
            self::assertSame([$beforeStat['dev'], $beforeStat['ino']], [$afterDetachStat['dev'], $afterDetachStat['ino']]);
            self::assertSame('application data', file_get_contents($markerPath));
        } finally {
            $ws->cleanup();
        }
    }

    private function dispatchComposerLifecycle(bool $dev, string $postEvent): void
    {
        $prev = getenv('COMPOSER');
        putenv('COMPOSER='.$this->workspace->path('composer.json'));
        try {
            $composer = (new Factory())->createComposer(new NullIO(), $this->workspace->path('composer.json'), true, null, true, true);
            $dispatcher = $composer->getEventDispatcher();
            $dispatcher->addSubscriber(new Plugin());
            $dispatcher->dispatchScript(ScriptEvents::POST_AUTOLOAD_DUMP, $dev);
            $dispatcher->dispatchScript($postEvent, $dev);
        } finally {
            putenv(false === $prev ? 'COMPOSER' : 'COMPOSER='.$prev);
        }
    }
}
