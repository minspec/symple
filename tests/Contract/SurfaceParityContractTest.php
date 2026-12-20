<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Operations;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use Minspec\Symple\Tests\Support\TestKit\CalibrationContractEvaluator;
use Minspec\Symple\Tests\Support\TestKit\CliSurfaceAdapter;
use Minspec\Symple\Tests\Support\TestKit\MateSurfaceAdapter;
use Minspec\Symple\Tests\Support\TestKit\OverlayContractEvaluator;
use PHPUnit\Framework\TestCase;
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

        $cliAdapter = new CliSurfaceAdapter($this->operations, $this->root);
        $mateAdapter = new MateSurfaceAdapter($this->operations, $this->root);

        foreach (['overlay', 'drift', 'calibrate'] as $action) {
            $cliEnvelope = $cliAdapter->intel($action);
            self::assertSame('completed', $cliEnvelope['status']);
            self::assertSame($action, $cliEnvelope['data']['action'] ?? null);

            $mateEnvelope = $mateAdapter->intel($action);

            self::assertSame(
                $this->stripVolatileTimings($cliEnvelope),
                $this->stripVolatileTimings($mateEnvelope),
                sprintf('CLI and Mate payloads diverged for intel action %s.', $action),
            );
        }

        // Verify calibrate payload through the independent CalibrationContractEvaluator.
        $calibratePayload = $cliAdapter->intel('calibrate');
        $calData = $calibratePayload['data'] ?? [];
        $verdict = (new CalibrationContractEvaluator())->evaluateStandardReport([
            'status' => $calData['calibration_status'] ?? null,
            'calibrated' => $calData['calibrated'] ?? false,
            'orphan_controls' => $calData['orphan_controls'] ?? [],
            'results' => $calData['results'] ?? [],
        ]);
        self::assertTrue($verdict->passed, $verdict->detail);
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

        $cliAdapter = new CliSurfaceAdapter($this->operations, $this->root);
        $mateAdapter = new MateSurfaceAdapter($this->operations, $this->root);

        $cliOverlay = $cliAdapter->intel('overlay', buffersJson: $buffersJson);
        self::assertSame('completed', $cliOverlay['status']);

        $mateOverlay = $mateAdapter->intel('overlay', buffersJson: $buffersJson);
        self::assertSame(
            $this->stripVolatileTimings($cliOverlay),
            $this->stripVolatileTimings($mateOverlay),
            'CLI and Mate intel overlay payloads with --buffers must match identically.',
        );

        // Verify exact structured findings against dev/conf/contracts/multi_plane.yml.
        $overlayData = (array) ($cliOverlay['data'] ?? []);
        self::assertContains('buffer', $overlayData['planes'] ?? []);
        self::assertContains('disk', $overlayData['planes'] ?? []);
        $overlayVerdict = (new OverlayContractEvaluator())->evaluate($overlayData);
        self::assertTrue($overlayVerdict->passed, $overlayVerdict->detail);

        // `symple intel drift --buffers=...` also matches Mate and emits drift findings.
        $cliDrift = $cliAdapter->intel('drift', buffersJson: $buffersJson);
        $mateDrift = $mateAdapter->intel('drift', buffersJson: $buffersJson);
        self::assertSame($this->stripVolatileTimings($cliDrift), $this->stripVolatileTimings($mateDrift));
        self::assertNotEmpty($cliDrift['data']['findings'] ?? $cliDrift['data']['drift'] ?? [], 'intel drift with modified buffer must emit drift findings.');

        // Disk file remains 100% untouched byte-for-byte.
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
