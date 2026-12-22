<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests;

use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

/**
 * Unified verification of EnvironmentSetup, EnvironmentStatus, SetupOwnership,
 * client binding merges/detach, saved execution trust, and custom extra.symple paths.
 */
final class EnvironmentSetupTest extends TestCase
{
    private TempWorkspace $workspace;
    private SurfaceDriver $driver;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-setup', 'application with spaces');
        $canary = '<?php file_put_contents('.var_export($this->workspace->path('application-executed'), true).', "executed");';
        $this->workspace->writeFiles([
            'src/Custom.php' => '<?php namespace App; final class Custom { public const VALUE = "keep"; }',
            'templates/example.html.twig' => '<span>{{ value }}</span>',
            'vendor/autoload.php' => $canary,
            'vendor/composer/installed.php' => $canary,
            'bin/console' => $canary,
            'AGENTS.md' => "# Application guidance\n\nKeep this application's decisions.\n",
        ])->writeJson('composer.json', [
            'name' => 'example/consumer',
            'require' => ['php' => '>=8.4.1', 'symfony/framework-bundle' => '8.3.*@dev'],
            'require-dev' => ['minspec/symple' => '^0.2'],
        ])->writeInstalledPackages(['symfony/framework-bundle' => '8.3.x-dev']);
        $this->driver = new SurfaceDriver($this->workspace->root);
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testPlanningStaticInspectionAndConsentGatesNeverExecuteOrWrite(): void
    {
        $before = $this->workspace->snapshot();
        foreach ([['setup', []], ['environment', []], ['environment', ['--probe' => true]], ['prepare', []]] as [$op, $opts]) {
            [$code, $result] = $this->driver->cli($op, $opts);
            self::assertNotSame('failed', $result['status'], $op);
            if ('setup' === $op || ([] === $opts && 'environment' === $op)) {
                self::assertSame(0, $code, json_encode($result));
            } else {
                self::assertSame(2, $code, 'Untrusted probe/prepare must exit 2: '.json_encode($result));
                self::assertSame('incomplete', $result['status']);
            }
            self::assertSame([], $result['changes']);
            self::assertSame($before, $this->workspace->snapshot());
        }
        self::assertFileDoesNotExist($this->workspace->path('application-executed'));
    }

    public function testSetupConfiguresWithoutRunningSecondInstallerAndIsIdempotent(): void
    {
        $this->workspace->writeFiles([
            'mate/config.php' => "<?php return [];\n",
            'vendor/bin/mate' => (string) file_get_contents($this->workspace->path('vendor/autoload.php')),
            'composer.lock' => "{\"packages\": [], \"packages-dev\": []}\n",
        ]);
        $manifest = file_get_contents($this->workspace->path('composer.json'));
        $lock = file_get_contents($this->workspace->path('composer.lock'));
        $marker = $this->workspace->base.'/resolver-invoked';
        $fakeComposer = $this->workspace->base.'/composer';
        file_put_contents($fakeComposer, "#!/bin/sh\ntouch ".escapeshellarg($marker)."\nexit 9\n");
        chmod($fakeComposer, 0755);

        $path = getenv('PATH');
        putenv('PATH='.$this->workspace->base.PATH_SEPARATOR.$path);
        try {
            [$code, $result] = $this->driver->cli('setup', ['--apply' => true]);
            self::assertSame(0, $code, json_encode($result));
            self::assertSame('completed', $result['status']);
            self::assertFileDoesNotExist($marker);
            self::assertSame($manifest, file_get_contents($this->workspace->path('composer.json')));
            self::assertSame($lock, file_get_contents($this->workspace->path('composer.lock')));
            self::assertSame([], $result['data']['executions']);

            foreach (['mago.toml', '.symple/mago/config.toml', '.symple/mago/worker.php', '.symple/mago/.gitignore',
                'config/packages/dev/symple.php', '.symple/browser.mjs', '.symple/README.md', '.symple/mcp.json'] as $file) {
                self::assertFileExists($this->workspace->path($file), $file);
            }
            self::assertStringNotContainsString('[extension-hosts.', (string) file_get_contents($this->workspace->path('.symple/mago/config.toml')));
            self::assertFileDoesNotExist($this->workspace->path('.mcp.json'));
            self::assertFileDoesNotExist($this->workspace->path('.codex/config.toml'));
            self::assertFileDoesNotExist($this->workspace->path('application-executed'));

            $afterFirst = $this->workspace->snapshot();
            [$repeatCode, $repeat] = $this->driver->cli('setup', ['--apply' => true]);
            self::assertSame(0, $repeatCode);
            self::assertSame([], $repeat['changes']);
            self::assertSame($afterFirst, $this->workspace->snapshot());
        } finally {
            putenv('PATH='.$path);
        }
    }

    public function testCustomPathsDisabledModulesCustomClientAndBrowserBridgeRelativeSpecifiers(): void
    {
        $this->workspace->writeJson('composer.json', [
            'require' => ['php' => '>=8.4.1', 'symfony/framework-bundle' => '8.3.*@dev'],
            'extra' => [
                'symple' => [
                    'state-dir' => '.dev-tools',
                    'server-name' => 'custom-php-lsp',
                    'mago-config' => 'tools/mago.toml',
                    'modules' => ['browser' => false, 'profiler' => false],
                ],
            ],
        ])->writeJson('.cursor/mcp.json', [
            'mcpServers' => ['existing-tool' => ['command' => '/usr/bin/other']],
        ]);

        [$code, $applied] = $this->driver->cli('setup', ['--apply' => true, '--client' => 'custom', '--mcp-file' => '.cursor/mcp.json']);
        self::assertSame(0, $code, json_encode($applied));
        self::assertFileExists($this->workspace->path('tools/mago.toml'));
        self::assertFileExists($this->workspace->path('.dev-tools/mcp.json'));
        self::assertFileDoesNotExist($this->workspace->path('.dev-tools/browser.mjs'));
        self::assertFileDoesNotExist($this->workspace->path('config/packages/dev/symple.php'));
        $cursor = json_decode((string) file_get_contents($this->workspace->path('.cursor/mcp.json')), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('existing-tool', $cursor['mcpServers']);
        self::assertArrayHasKey('custom-php-lsp', $cursor['mcpServers']);
        self::assertContains('tools/mago.toml', $cursor['mcpServers']['custom-php-lsp']['args']);

        [$detachCode] = $this->driver->cli('detach', ['--apply' => true]);
        self::assertSame(0, $detachCode);
        $afterCursor = json_decode((string) file_get_contents($this->workspace->path('.cursor/mcp.json')), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('existing-tool', $afterCursor['mcpServers']);
        self::assertArrayNotHasKey('custom-php-lsp', $afterCursor['mcpServers']);

        // Root-level and nested browser bridges compute exact relative ESM specifiers.
        foreach (['browser.mjs' => './vendor/', 'tests/e2e/browser.mjs' => '../../vendor/'] as $bridge => $prefix) {
            $this->workspace->writeJson('composer.json', [
                'require' => ['php' => '>=8.4.1'],
                'extra' => ['symple' => ['browser-bridge' => $bridge]],
            ]);
            self::assertSame('completed', $this->driver->run('setup', ['apply' => true])['status']);
            $content = str_replace('"', "'", (string) file_get_contents($this->workspace->path($bridge)));
            self::assertStringContainsString("from '{$prefix}minspec/symple/resources/browser/diagnostics.mjs'", $content);
        }
    }

    public function testClientJsonAndTomlMergesPreserveConsumerDataBigintsAndDetachCleanly(): void
    {
        $mago = "version = \"1.61.0\"\n[source]\npaths = [\"custom-src\"]\n";
        $this->workspace->writeFiles([
            'mago.toml' => $mago,
            '.mcp.json' => "{\n    \"application_setting\": \"keep\",\n    \"modelBudget\": 123456789012345678901,\n    \"mcpServers\": {\n        \"existing\": {\"command\": \"consumer-owned\", \"args\": [\"keep\"], \"env\": {}, \"extraArgs\": []}\n    }\n}\n",
            '.codex/config.toml' => "# Consumer settings\napproval_policy = \"on-request\"\n[mcp_servers.existing]\ncommand = \"keep-me\"\n",
        ]);

        foreach (['claude', 'codex'] as $client) {
            // Consumer-owned mago.toml requires manual review (exit 2 / incomplete), while client configs still merge.
            [$code, $payload] = $this->driver->cli('setup', ['--apply' => true, '--client' => $client]);
            self::assertSame(2, $code, $client);
            self::assertSame('incomplete', $payload['status'], $client);
        }
        self::assertSame($mago, file_get_contents($this->workspace->path('mago.toml')));
        $mcpRaw = (string) file_get_contents($this->workspace->path('.mcp.json'));
        self::assertStringContainsString('123456789012345678901', $mcpRaw);
        self::assertStringNotContainsString('"123456789012345678901"', $mcpRaw);
        $decodedObj = json_decode($mcpRaw, flags: JSON_THROW_ON_ERROR);
        self::assertEquals(new \stdClass(), $decodedObj->mcpServers->existing->env);
        self::assertSame([], $decodedObj->mcpServers->existing->extraArgs);
        self::assertTrue(isset($decodedObj->mcpServers->{'symple-mago'}));

        file_put_contents($this->workspace->path('.codex/config.toml'), "\n[profiles.local]\nmodel = \"personal\"\n", FILE_APPEND);
        $beforeDetach = $this->workspace->snapshot();
        [, $plan] = $this->driver->cli('detach');
        self::assertSame([], $plan['changes']);
        self::assertSame($beforeDetach, $this->workspace->snapshot());

        [$detachCode] = $this->driver->cli('detach', ['--apply' => true]);
        self::assertSame(0, $detachCode);
        self::assertArrayNotHasKey('symple-mago', json_decode((string) file_get_contents($this->workspace->path('.mcp.json')), true)['mcpServers']);
        $codexAfter = (string) file_get_contents($this->workspace->path('.codex/config.toml'));
        self::assertStringContainsString('[mcp_servers.existing]', $codexAfter);
        self::assertStringContainsString('[profiles.local]', $codexAfter);
        self::assertStringNotContainsString('symple-mago', $codexAfter);

        // Setup after detach restores working integrations cleanly while tracking capabilities in environment.
        self::assertFalse($this->driver->cli('environment')[1]['data']['capabilities']['serena']['configured']);
        [$reSetupCode, $reSetup] = $this->driver->cli('setup', ['--apply' => true, '--client' => 'claude']);
        self::assertSame(2, $reSetupCode);
        self::assertSame('incomplete', $reSetup['status']);
        self::assertTrue($this->driver->cli('environment')[1]['data']['capabilities']['serena']['configured']);
    }

    public function testIncompleteReceiptsCannotAuthorizeSetupOrDetach(): void
    {
        $this->driver->cli('setup', ['--apply' => true, '--client' => 'claude']);
        $path = '.symple/setup-ownership.json';
        $receipt = json_decode((string) file_get_contents($this->workspace->path($path)), true, flags: JSON_THROW_ON_ERROR);
        foreach (['detached', 'meta', 'binding', 'server'] as $missing) {
            $invalid = $receipt;
            if ('binding' === $missing) {
                unset($invalid['meta']['.mcp.json']);
            } elseif ('server' === $missing) {
                unset($invalid['meta']['.mcp.json']['server_name']);
            } else {
                unset($invalid[$missing]);
            }
            $this->workspace->writeJson($path, $invalid);
            $before = $this->workspace->snapshot();
            foreach (['setup', 'detach'] as $operation) {
                self::assertSame(1, $this->driver->cli($operation, ['--apply' => true])[0], $missing);
                self::assertSame($before, $this->workspace->snapshot());
            }
        }
    }

    public function testConflictsEditedIntegrationsInvalidInputsAndSymlinkEscapesFailWithoutPartialWrites(): void
    {
        // 1. Conflicting Claude server & inline/dotted Codex definitions are preserved.
        $this->workspace->writeJson('.mcp.json', ['mcpServers' => ['symple-mago' => ['command' => 'my-custom']]]);
        [$code] = $this->driver->cli('setup', ['--apply' => true, '--client' => 'claude']);
        self::assertSame(2, $code);
        self::assertSame('my-custom', json_decode((string) file_get_contents($this->workspace->path('.mcp.json')), true)['mcpServers']['symple-mago']['command']);
        unlink($this->workspace->path('.mcp.json'));

        foreach (["[mcp_servers]\nsymple-mago = { command = \"own\" }\n", "mcp_servers.symple-mago.command = \"own\"\n"] as $toml) {
            $this->workspace->write('.codex/config.toml', $toml);
            [$cCode] = $this->driver->cli('setup', ['--apply' => true, '--client' => 'codex']);
            self::assertSame(2, $cCode);
            self::assertSame($toml, file_get_contents($this->workspace->path('.codex/config.toml')));
        }
        unlink($this->workspace->path('.codex/config.toml'));

        // 2. Edited wrapper & binding (or user-authored without receipt) are preserved on detach with exit 2.
        $this->driver->cli('setup', ['--apply' => true, '--client' => 'claude']);
        file_put_contents($this->workspace->path('.symple/browser.mjs'), "\nexport const custom = 1;\n", FILE_APPEND);
        $editedBytes = file_get_contents($this->workspace->path('.symple/browser.mjs'));
        [$dCode, $dRes] = $this->driver->cli('detach', ['--apply' => true]);
        self::assertSame(2, $dCode);
        self::assertSame($editedBytes, file_get_contents($this->workspace->path('.symple/browser.mjs')));
        self::assertStringContainsString('.symple/browser.mjs', json_encode($dRes['data'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        // 3. Invalid JSON, escaping symlink, non-dir parent, and invalid host path fail BEFORE any writes.
        $fresh = TempWorkspace::create('symple-fail-closed');
        try {
            $fresh->writeJson('composer.json', ['name' => 'acme/bad']);
            $fresh->write('.mcp.json', "{broken\n");
            $snap = $fresh->snapshot();
            self::assertSame(1, (new SurfaceDriver($fresh->root))->cli('setup', ['--apply' => true, '--client' => 'claude'])[0]);
            self::assertSame($snap, $fresh->snapshot());

            unlink($fresh->path('.mcp.json'));
            mkdir($fresh->base.'/outside');
            symlink($fresh->base.'/outside', $fresh->path('.symple'));
            $snap2 = $fresh->snapshot();
            self::assertSame(1, (new SurfaceDriver($fresh->root))->cli('setup', ['--apply' => true])[0]);
            self::assertSame($snap2, $fresh->snapshot());

            unlink($fresh->path('.symple'));
            $fresh->write('.codex', 'application-file');
            $snap3 = $fresh->snapshot();
            self::assertSame(1, (new SurfaceDriver($fresh->root))->cli('setup', ['--apply' => true, '--client' => 'codex'])[0]);
            self::assertSame($snap3, $fresh->snapshot());
            unlink($fresh->path('.codex'));

            $snap4 = $fresh->snapshot();
            self::assertSame(1, (new SurfaceDriver($fresh->root))->cli('setup', ['--apply' => true, '--host-project-root' => 'relative/path'])[0]);
            self::assertSame($snap4, $fresh->snapshot());
        } finally {
            $fresh->cleanup();
        }
    }

    public function testFlexProfilerDirectoryHostMappingAndMagoPlatformTarget(): void
    {
        $host = '/host/projects/consumer with spaces';
        $this->workspace->writeJson('composer.json', [
            'name' => 'example/consumer',
            'require' => ['php' => '>=8.4.1'],
            'config' => ['bin-dir' => 'tools/bin', 'platform' => ['php' => '8.5.4']],
            'extra' => ['symfony' => ['root-dir' => 'app'], 'config-dir' => 'settings'],
        ]);

        [$code] = $this->driver->cli('setup', ['--apply' => true, '--client' => 'claude', '--host-project-root' => $host]);
        self::assertSame(0, $code);
        self::assertFileExists($this->workspace->path('app/settings/packages/dev/symple.php'));
        self::assertTrue($this->driver->cli('environment')[1]['data']['capabilities']['profiler']['configured']);

        $mcp = json_decode((string) file_get_contents($this->workspace->path('.mcp.json')), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($host.'/tools/bin/symple-mago', $mcp['mcpServers']['symple-mago']['command']);
        self::assertSame(['--project-root', $host, 'serena'], $mcp['mcpServers']['symple-mago']['args']);

        $magoToml = (string) file_get_contents($this->workspace->path('mago.toml'));
        self::assertStringContainsString('php-version = "8.5"', $magoToml);
        self::assertStringContainsString('"templates"', $magoToml);

        // Application-owned profiler policy is preserved across setup & detach.
        $ownPolicy = "<?php // Application-owned policy.\n";
        $this->workspace->write('app/settings/packages/dev/symple.php', $ownPolicy);
        $this->driver->cli('setup', ['--apply' => true]);
        $this->driver->cli('detach', ['--apply' => true]);
        self::assertSame($ownPolicy, file_get_contents($this->workspace->path('app/settings/packages/dev/symple.php')));
    }

    public function testSavedProjectTrustRequiresExplicitLiteralTruePreservesTransitionsAndWorksInMate(): void
    {
        // 1. Default setup never saves trust; only literal boolean true in Operations/CLI/Mate saves it.
        foreach ([false, 'true', 1, true] as $val) {
            $res = $this->driver->run('setup', ['apply' => true, 'save_project_trust' => $val]);
            self::assertSame('completed', $res['status']);
            self::assertSame(true === $val, $res['data']['mcp_binding']['requested_saved_project_trust']);
            $args = json_decode((string) file_get_contents($this->workspace->path('.symple/mcp.json')), true)['mcpServers']['symple-mago']['args'];
            self::assertSame(true === $val, in_array('--trust-project-code', $args, true));
            self::assertNotContains('--write', $args);
            unlink($this->workspace->path('.symple/mcp.json'));
        }

        // 2. Mate setup saves trust ONLY when explicitly requested with apply=true & saveProjectTrust=true.
        $plan = $this->driver->mate('setup', ['saveProjectTrust' => true]);
        self::assertSame('plan', $plan['data']['mode']);
        self::assertSame([], $plan['changes']);

        $mateTrusted = $this->driver->mate('setup', ['apply' => true, 'saveProjectTrust' => true]);
        self::assertSame('completed', $mateTrusted['status']);
        self::assertContains('--trust-project-code', json_decode((string) file_get_contents($this->workspace->path('.symple/mcp.json')), true)['mcpServers']['symple-mago']['args']);

        // 3. Flipping trust on an existing binding preserves it and returns incomplete (exit 2) without mutating disk.
        $this->driver->cli('setup', ['--apply' => true, '--client' => 'claude', '--save-project-trust' => true]);
        $before = $this->workspace->snapshot();
        [$flipCode, $flip] = $this->driver->cli('setup', ['--apply' => true, '--client' => 'claude']);
        self::assertSame(2, $flipCode);
        self::assertSame('incomplete', $flip['status']);
        self::assertFalse($flip['data']['mcp_binding']['verified']);
        self::assertSame([], $flip['changes']);
        self::assertSame($before, $this->workspace->snapshot());
        self::assertFileDoesNotExist($this->workspace->path('application-executed'));
    }

    public function testCustomIntegrationsRemainUnknownWithoutExecutingAndDebugProbeIsIndependent(): void
    {
        $this->driver->cli('setup', ['--apply' => true]);
        $this->workspace->writeJson('.symple/mcp.json', ['mcpServers' => ['symple-mago' => ['command' => './custom']]]);
        $this->workspace->write('.symple/browser.mjs', "import { writeFileSync } from 'node:fs'; writeFileSync('../browser-loaded', 'yes');\n");
        $caps = $this->driver->cli('environment')[1]['data']['capabilities'];
        self::assertSame([null, null], [$caps['serena']['configured'], $caps['browser']['configured']]);
        self::assertFileDoesNotExist($this->workspace->path('browser-loaded'));

        // DebugBundle installation vs native console probe are independent observations.
        $this->workspace->write('bin/console', "<?php if (['help', 'server:dump'] === array_slice(\$argv, 1, 2)) { exit((int) file_get_contents(__DIR__.'/debug-exit')); } echo '{\"commands\":[]}';\n");
        $this->workspace->write('bin/debug-exit', '0');
        $this->workspace->writeInstalledPackages(['symfony/debug-bundle' => '8.3.x-dev']);

        self::assertSame('not_probed', $this->driver->cli('environment')[1]['data']['capabilities']['debug']['observed']);
        self::assertSame('command_available', $this->driver->cli('environment', ['--probe' => true, '--trust-project-code' => true])[1]['data']['capabilities']['debug']['observed']);
        $this->workspace->write('bin/debug-exit', '7');
        $failed = $this->driver->cli('environment', ['--probe' => true, '--trust-project-code' => true])[1]['data'];
        self::assertSame('probe_failed', $failed['capabilities']['debug']['observed']);
        self::assertSame(7, $failed['probes']['debug']['exit_code']);
    }
}
