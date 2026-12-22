<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class SurfaceParityContractTest extends TestCase
{
    private TempWorkspace $workspace;
    private SurfaceDriver $driver;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-surface-parity');
        $this->driver = new SurfaceDriver($this->workspace->root);
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testCliAndMateReturnIdenticalPayloadsAcrossProjectDetachDocsAstAndIntel(): void
    {
        $app = (new PreparedWorkspaceFixture($this->workspace->root))->publishOrderOverlayApp(
            name: 'acme/surface-parity',
            extraFiles: [
                'README.md' => "# App\n\n## Setup\n\nBody.\n\n### Child\n\nSub body.\n",
                'config/services.yaml' => "services: {}\n",
            ],
            preparationId: str_repeat('f', 32),
        );
        $before = $this->workspace->snapshot($this->workspace->root);

        // 1. Project inspection, detach plan, AST query, and docs section (proving includeSubsections=false bugfix!).
        $this->driver->assertCliMateParity('inspect', [], 'project', expectedExitCode: 0);
        $detach = $this->driver->assertCliMateParity('detach', [], 'detach', expectedExitCode: 2);
        self::assertSame('incomplete', $detach['cli']['status']);
        $this->driver->assertCliMateParity('ast', ['language' => 'php', '--kind' => 'class'], 'ast', ['language' => 'php', 'kind' => 'class'], expectedExitCode: 0);

        $docsNoSub = $this->driver->assertCliMateParity(
            'docs',
            ['action' => 'section', '--path' => 'README.md', '--heading' => 'setup', '--no-include-subsections' => true],
            'docs',
            ['action' => 'section', 'path' => 'README.md', 'heading' => 'setup', 'includeSubsections' => false],
            expectedExitCode: 0,
        )['cli']['data'];
        self::assertTrue($docsNoSub['found'] ?? false);
        self::assertStringNotContainsString('Sub body.', (string) ($docsNoSub['section']['content'] ?? ''));

        // 2. Overlay, drift, and calibrate parity without buffers.
        foreach (['overlay', 'drift', 'calibrate'] as $action) {
            $res = $this->driver->assertCliMateParity('intel', ['action' => $action], 'intel', ['action' => $action], expectedExitCode: 0);
            self::assertSame('completed', $res['cli']['status']);
            self::assertSame($action, $res['cli']['data']['action'] ?? null);
        }

        // 3. Unsaved --buffers JSON overlay & drift parity without touching disk.
        $buffersJson = json_encode(['src/Controller/OrderController.php' => $app['buffered_controller']], JSON_THROW_ON_ERROR);
        $overlay = $this->driver->assertCliMateParity(
            'intel',
            ['action' => 'overlay', '--buffers' => $buffersJson],
            'intel',
            ['action' => 'overlay', 'buffers' => $buffersJson],
            expectedExitCode: 0,
        )['cli']['data'];

        self::assertContains('buffer', $overlay['planes'] ?? []);
        self::assertContains('disk', $overlay['planes'] ?? []);
        MultiPlaneDriftContractTest::assertHasFinding($overlay['findings'] ?? [], 'plane_drift', 'route:order_checkout', ['buffer', 'disk'], 'removed_in_buffer');
        MultiPlaneDriftContractTest::assertHasFinding($overlay['findings'] ?? [], 'plane_drift', 'route:billing_checkout', ['buffer', 'disk'], 'added_in_buffer');
        MultiPlaneDriftContractTest::assertHasFinding($overlay['findings'] ?? [], 'broken_reference', 'template:order/nav.html.twig', missingTarget: 'route:order_checkout');

        $drift = $this->driver->assertCliMateParity(
            'intel',
            ['action' => 'drift', '--buffers' => $buffersJson],
            'intel',
            ['action' => 'drift', 'buffers' => $buffersJson],
            expectedExitCode: 0,
        )['cli']['data'];
        self::assertNotEmpty($drift['findings'] ?? [], 'intel drift with modified buffer must emit structured findings.');
        self::assertSame($before, $this->workspace->snapshot($this->workspace->root));
    }

    public function testInvalidBuffersAndNegativeMateIntelArgumentsFailClosed(): void
    {
        (new PreparedWorkspaceFixture($this->workspace->root))->publishOrderOverlayApp(name: 'acme/surface-invalid');

        foreach (['{broken-json', '["not-a-map"]', '{"../escape.php":"<?php"}', '{"src/A.php":123}'] as $badBuffers) {
            [$code, $res] = $this->driver->cli('intel', ['action' => 'overlay', '--buffers' => $badBuffers]);
            self::assertSame(1, $code, $badBuffers);
            self::assertSame('failed', $res['status'], $badBuffers);
            self::assertSame('invalid_input', $res['error']['type'] ?? null, $badBuffers);
        }

        $negDepth = $this->driver->mate('intel', ['action' => 'trace', 'query' => 'route:order_checkout', 'depth' => -1]);
        self::assertSame('failed', $negDepth['status']);
        self::assertSame('invalid_input', $negDepth['error']['type'] ?? null);

        $negLimit = $this->driver->mate('intel', ['action' => 'anomalies', 'limit' => -5]);
        self::assertSame('failed', $negLimit['status']);
        self::assertSame('invalid_input', $negLimit['error']['type'] ?? null);
    }
}
