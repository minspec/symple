<?php

declare(strict_types=1);

namespace Xormania\SymfonyDev\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Xormania\SymfonyDev\Operations;

final class EnvironmentSetupTest extends TestCase
{
    private string $root;
    private Operations $operations;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/sf-dev-setup-'.bin2hex(random_bytes(8));
        mkdir($this->root.'/src', 0777, true);
        $this->operations = Operations::create();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testSetupRespectsDisabledModulesAndCustomPathsAndServerName(): void
    {
        file_put_contents($this->root.'/composer.json', json_encode([
            'require' => ['php' => '^8.4', 'symfony/framework-bundle' => '^8.0'],
            'extra' => [
                'symfony-dev' => [
                    'state-dir' => '.dev-tools',
                    'server-name' => 'custom-php-lsp',
                    'mago-config' => 'tools/mago.toml',
                    'modules' => [
                        'browser' => false,
                        'profiler' => false,
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        // Existing sibling MCP server in a custom client file must be preserved without collision.
        mkdir($this->root.'/.cursor', 0777, true);
        file_put_contents($this->root.'/.cursor/mcp.json', json_encode([
            'mcpServers' => ['existing-tool' => ['command' => '/usr/bin/other']],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");

        $plan = $this->operations->run('setup', [
            'project_root' => $this->root,
            'apply' => false,
            'client' => 'custom',
            'mcp_file' => '.cursor/mcp.json',
        ]);
        self::assertSame('completed', $plan['status']);
        self::assertSame('plan', $plan['data']['mode']);
        self::assertSame('custom-php-lsp', $plan['data']['mcp_binding']['server_name']);
        self::assertFileDoesNotExist($this->root.'/tools/mago.toml');

        $applied = $this->operations->run('setup', [
            'project_root' => $this->root,
            'apply' => true,
            'client' => 'custom',
            'mcp_file' => '.cursor/mcp.json',
        ]);
        self::assertSame('completed', $applied['status']);
        self::assertFileExists($this->root.'/tools/mago.toml');
        self::assertFileExists($this->root.'/.dev-tools/mago/config.toml');
        self::assertFileExists($this->root.'/.dev-tools/mcp.json');
        self::assertFileDoesNotExist($this->root.'/.dev-tools/browser.mjs');
        self::assertFileDoesNotExist($this->root.'/config/packages/dev/symfony_dev.php');
        self::assertFileDoesNotExist($this->root.'/mago.toml');
        self::assertFileDoesNotExist($this->root.'/.uxor');

        $cursorMcp = json_decode((string) file_get_contents($this->root.'/.cursor/mcp.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('existing-tool', $cursorMcp['mcpServers']);
        self::assertArrayHasKey('custom-php-lsp', $cursorMcp['mcpServers']);
        self::assertContains('--config', $cursorMcp['mcpServers']['custom-php-lsp']['args']);
        self::assertContains('tools/mago.toml', $cursorMcp['mcpServers']['custom-php-lsp']['args']);

        // Detach removes ONLY our owned entry and keeps sibling MCP servers intact.
        $detached = $this->operations->run('detach', ['project_root' => $this->root, 'apply' => true]);
        self::assertSame('completed', $detached['status']);
        $afterCursorMcp = json_decode((string) file_get_contents($this->root.'/.cursor/mcp.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('existing-tool', $afterCursorMcp['mcpServers']);
        self::assertArrayNotHasKey('custom-php-lsp', $afterCursorMcp['mcpServers']);
        self::assertFileDoesNotExist($this->root.'/.dev-tools/mago/worker.php');
    }

    public function testCustomTomlClientPreservesExistingServersAndDetachesCleanly(): void
    {
        file_put_contents($this->root.'/composer.json', json_encode([
            'require' => ['php' => '^8.4'],
        ], JSON_THROW_ON_ERROR));
        mkdir($this->root.'/.codex', 0777, true);
        file_put_contents($this->root.'/.codex/config.toml', "[mcp_servers.other]\ncommand = \"/usr/bin/other\"\n");

        $applied = $this->operations->run('setup', [
            'project_root' => $this->root,
            'apply' => true,
            'client' => 'codex',
            'server_name' => 'sf-lsp',
        ]);
        self::assertSame('completed', $applied['status']);
        $toml = (string) file_get_contents($this->root.'/.codex/config.toml');
        self::assertStringContainsString('[mcp_servers.other]', $toml);
        self::assertStringContainsString('[mcp_servers.sf-lsp]', $toml);

        $detached = $this->operations->run('detach', ['project_root' => $this->root, 'apply' => true]);
        self::assertSame('completed', $detached['status']);
        $after = (string) file_get_contents($this->root.'/.codex/config.toml');
        self::assertStringContainsString('[mcp_servers.other]', $after);
        self::assertStringNotContainsString('[mcp_servers.sf-lsp]', $after);
    }

    public function testRootLevelAndNestedBrowserBridgeUseRelativeModuleSpecifiers(): void
    {
        file_put_contents($this->root.'/composer.json', json_encode([
            'require' => ['php' => '^8.4'],
            'extra' => [
                'symfony-dev' => [
                    'browser-bridge' => 'browser.mjs',
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $applied = $this->operations->run('setup', ['project_root' => $this->root, 'apply' => true]);
        self::assertSame('completed', $applied['status']);
        $rootBridge = (string) file_get_contents($this->root.'/browser.mjs');
        self::assertStringContainsString(
            "import { recordBrowserDiagnostics } from './vendor/xormania/symfony-dev/resources/browser/diagnostics.mjs';",
            str_replace('"', "'", $rootBridge)
        );
        self::assertStringNotContainsString(
            'from "vendor/xormania/symfony-dev/resources/browser/diagnostics.mjs"',
            $rootBridge
        );

        // Nested browser bridge (depth 2) uses ../../ relative specifier.
        file_put_contents($this->root.'/composer.json', json_encode([
            'require' => ['php' => '^8.4'],
            'extra' => [
                'symfony-dev' => [
                    'browser-bridge' => 'tests/e2e/browser.mjs',
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $nested = $this->operations->run('setup', ['project_root' => $this->root, 'apply' => true]);
        self::assertSame('completed', $nested['status']);
        $nestedBridge = (string) file_get_contents($this->root.'/tests/e2e/browser.mjs');
        self::assertStringContainsString(
            'from "../../vendor/xormania/symfony-dev/resources/browser/diagnostics.mjs"',
            $nestedBridge
        );
    }
}
