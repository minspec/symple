<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Console\Application;
use Minspec\Symple\Mate\Capabilities;
use Minspec\Symple\Operations;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class SurfaceParityContractTest extends TestCase
{
    private string $directory;
    private string $root;
    private Operations $operations;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-surface-parity-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        mkdir($this->root, 0777, true);
        $this->operations = Operations::create();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testCliAndMateReturnIdenticalPayloadsForOverlayDriftAndCalibrate(): void
    {
        $this->prepareApplicationFixture();

        $cli = new Application($this->operations);
        $tester = new CommandTester($cli->find('intel'));
        $capabilities = new Capabilities($this->operations, $this->root);

        foreach (['overlay', 'drift', 'calibrate'] as $action) {
            $exitCode = $tester->execute([
                'action' => $action,
                '--format' => 'json',
                '--project-root' => $this->root,
            ]);
            self::assertSame(0, $exitCode, sprintf('CLI symple intel %s failed: %s', $action, $tester->getDisplay()));
            $cliEnvelope = json_decode($tester->getDisplay(), true, 128, JSON_THROW_ON_ERROR);
            self::assertSame('completed', $cliEnvelope['status']);
            self::assertSame($action, $cliEnvelope['data']['action'] ?? null);

            $mateRaw = $capabilities->intel(action: $action);
            $mateEnvelope = ResponseEncoder::decode($mateRaw)['untrusted_data'];

            self::assertSame(
                $this->stripVolatileTimings($cliEnvelope),
                $this->stripVolatileTimings($mateEnvelope),
                sprintf('CLI and Mate payloads diverged for intel action %s.', $action),
            );
        }

        // Verify calibrate payload runs real broken & valid controls across all 5 production observers.
        $tester->execute([
            'action' => 'calibrate',
            '--format' => 'json',
            '--project-root' => $this->root,
        ]);
        $calibratePayload = json_decode($tester->getDisplay(), true, 128, JSON_THROW_ON_ERROR);
        self::assertSame('calibrated', $calibratePayload['data']['calibration_status'] ?? null);
        self::assertTrue($calibratePayload['data']['calibrated'] ?? false);
        self::assertGreaterThanOrEqual(5, $calibratePayload['data']['expected_controls_count'] ?? 0);
        self::assertGreaterThanOrEqual(5, $calibratePayload['data']['valid_controls_count'] ?? 0);
        self::assertIsArray($calibratePayload['data']['results'] ?? null);
        foreach (['plane_drift', 'wiring_integrity', 'security', 'worker_safety', 'coverage_strength'] as $observerName) {
            self::assertTrue($calibratePayload['data']['results'][$observerName]['calibrated'] ?? false);
            self::assertGreaterThanOrEqual(1, $calibratePayload['data']['results'][$observerName]['true_positives'] ?? 0);
        }
    }

    public function testIntelOverlayWithUnsavedBuffersJsonDetectsCrossPlaneDriftWithoutTouchingDisk(): void
    {
        $diskController = $this->prepareApplicationFixture();
        $controllerPath = $this->root.'/src/Controller/OrderController.php';
        $shaBefore = hash_file('sha256', $controllerPath);

        $unsavedBuffer = str_replace("name: 'order_checkout'", "name: 'billing_checkout'", $diskController);
        $buffersJson = json_encode([
            'src/Controller/OrderController.php' => $unsavedBuffer,
        ], JSON_THROW_ON_ERROR);

        $cli = new Application($this->operations);
        $tester = new CommandTester($cli->find('intel'));
        $capabilities = new Capabilities($this->operations, $this->root);

        // 1. Run CLI `symple intel overlay --buffers=...`
        $exitCode = $tester->execute([
            'action' => 'overlay',
            '--buffers' => $buffersJson,
            '--format' => 'json',
            '--project-root' => $this->root,
        ]);
        self::assertSame(0, $exitCode, 'symple intel overlay --buffers failed: '.$tester->getDisplay());
        $cliOverlay = json_decode($tester->getDisplay(), true, 128, JSON_THROW_ON_ERROR);
        self::assertSame('completed', $cliOverlay['status']);

        // 2. Mate `Capabilities::intel(action: 'overlay', buffers: ...)` returns identical structured payload!
        $mateOverlay = ResponseEncoder::decode($capabilities->intel(action: 'overlay', buffers: $buffersJson))['untrusted_data'];
        self::assertSame(
            $this->stripVolatileTimings($cliOverlay),
            $this->stripVolatileTimings($mateOverlay),
            'CLI and Mate intel overlay payloads with --buffers must match identically.',
        );

        // 3. Payload must surface cross-plane drift involving buffer + renamed route without touching disk!
        $overlayJson = strtolower(json_encode($cliOverlay['data'], JSON_THROW_ON_ERROR));
        self::assertStringContainsString('buffer', $overlayJson);
        self::assertStringContainsString('billing_checkout', $overlayJson);
        self::assertStringContainsString('order_checkout', $overlayJson);
        self::assertTrue(
            str_contains($overlayJson, 'drift') || str_contains($overlayJson, 'broken'),
            'Overlay with renamed unsaved buffer must surface drift or broken-reference findings.',
        );

        // 4. `symple intel drift --buffers=...` also matches Mate and reports drift findings!
        $driftExit = $tester->execute([
            'action' => 'drift',
            '--buffers' => $buffersJson,
            '--format' => 'json',
            '--project-root' => $this->root,
        ]);
        self::assertSame(0, $driftExit, 'symple intel drift --buffers failed: '.$tester->getDisplay());
        $cliDrift = json_decode($tester->getDisplay(), true, 128, JSON_THROW_ON_ERROR);
        $mateDrift = ResponseEncoder::decode($capabilities->intel(action: 'drift', buffers: $buffersJson))['untrusted_data'];
        self::assertSame($this->stripVolatileTimings($cliDrift), $this->stripVolatileTimings($mateDrift));
        self::assertNotEmpty($cliDrift['data']['findings'] ?? $cliDrift['data']['drift'] ?? [], 'intel drift with modified buffer must emit drift findings.');

        // 5. Disk file remains 100% untouched byte-for-byte.
        self::assertSame($shaBefore, hash_file('sha256', $controllerPath));
        self::assertSame($diskController, file_get_contents($controllerPath));
    }

    private function prepareApplicationFixture(): string
    {
        $diskController = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class OrderController extends AbstractController
{
    #[Route('/checkout', name: 'order_checkout', methods: ['GET', 'POST'])]
    public function checkout(): Response
    {
        return $this->render('order/nav.html.twig');
    }
}
PHP;

        (new PreparedWorkspaceFixture($this->root))
            ->writeBaseSkeleton('acme/surface-parity', [
                ['name' => 'symfony/framework-bundle', 'version' => '8.0.5'],
                ['name' => 'symfony/twig-bundle', 'version' => '8.0.5'],
            ])
            ->writeFiles([
                'src/Controller/OrderController.php' => $diskController,
                'templates/order/nav.html.twig' => "<a href=\"{{ path('order_checkout') }}\">Checkout</a>\n",
                'var/symple/browser-diagnostics.json' => json_encode([
                    'version' => 1,
                    'responses' => [
                        [
                            'requestId' => 1,
                            'method' => 'GET',
                            'url' => 'http://localhost/checkout',
                            'turboFrame' => null,
                            'token' => 'toksurface200',
                            'status' => 200,
                        ],
                    ],
                    'requestFailures' => [],
                    'pageErrors' => [],
                ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
            ])
            ->publishPrepared(
                container: [
                    'definitions' => [
                        'App\\Controller\\OrderController' => [
                            'class' => 'App\\Controller\\OrderController',
                            'arguments' => [],
                            'tags' => [],
                        ],
                    ],
                    'aliases' => [],
                ],
                publishGraph: true,
                routes: [
                    'order_checkout' => [
                        'path' => '/checkout',
                        'method' => 'GET|POST',
                        'host' => 'ANY',
                        'scheme' => 'ANY',
                        'defaults' => ['_controller' => 'App\\Controller\\OrderController::checkout'],
                    ],
                ],
                preparationId: str_repeat('f', 32),
            );

        return $diskController;
    }

    /**
     * Strip only wall-clock millisecond counters (`elapsed_ms`, `remaining_ms`) so
     * strict structural parity assertions never flake on 1ms timer jitter.
     *
     * @param mixed $value
     *
     * @return mixed
     */
    private function stripVolatileTimings(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $normalized = [];
        foreach ($value as $k => $v) {
            if ('elapsed_ms' === $k || 'remaining_ms' === $k) {
                $normalized[$k] = '<clock>';
                continue;
            }
            $normalized[$k] = $this->stripVolatileTimings($v);
        }

        return $normalized;
    }
}
