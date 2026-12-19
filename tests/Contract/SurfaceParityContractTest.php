<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Console\Application;
use Minspec\Symple\Mate\Capabilities;
use Minspec\Symple\Operations;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\SymfonyGraphBuilder;
use Minspec\Symple\SymfonyPreparation;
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

        // Verify calibrate payload includes structured observer results.
        $tester->execute([
            'action' => 'calibrate',
            '--format' => 'json',
            '--project-root' => $this->root,
        ]);
        $calibratePayload = json_decode($tester->getDisplay(), true, 128, JSON_THROW_ON_ERROR);
        self::assertIsArray($calibratePayload['data']['results'] ?? null);
        self::assertNotEmpty($calibratePayload['data']['results']);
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

        $files = [
            'composer.json' => json_encode([
                'name' => 'acme/surface-parity',
                'autoload' => ['psr-4' => ['App\\' => 'src/']],
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
            'composer.lock' => "{}\n",
            'bin/console' => "#!/usr/bin/env php\n<?php\n",
            'mago.toml' => "extends = [\".symple/mago/config.toml\"]\n",
            'vendor/autoload.php' => "<?php\n",
            'vendor/carthage-software/mago/composer/src/Sdk/Worker.php' => "<?php\n",
            'vendor/byte-kitsune/mago-symfony-wiring/src/Extension.php' => "<?php\n",
            'vendor/byte-kitsune/mago-symfony-wiring/bin/create-container-reference.php' => "<?php\n",
            'vendor/composer/installed.json' => json_encode([
                'packages' => [
                    ['name' => 'carthage-software/mago', 'version' => '1.61.0'],
                    ['name' => 'byte-kitsune/mago-symfony-wiring', 'version' => '1.3.1'],
                    ['name' => 'symfony/framework-bundle', 'version' => '8.0.5'],
                    ['name' => 'symfony/twig-bundle', 'version' => '8.0.5'],
                ],
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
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
        ];

        foreach ($files as $rel => $content) {
            $abs = $this->root.'/'.$rel;
            if (!is_dir(dirname($abs))) {
                mkdir(dirname($abs), 0777, true);
            }
            file_put_contents($abs, $content);
        }

        foreach (SymfonyPreparation::configurationFiles() as $rel => $content) {
            $abs = $this->root.'/'.$rel;
            if (!is_dir(dirname($abs))) {
                mkdir(dirname($abs), 0777, true);
            }
            file_put_contents($abs, $content);
        }

        $paths = PreparationSnapshot::pathsFor();
        file_put_contents($this->root.'/'.$paths['config'], PreparationSnapshot::activeConfig());

        $container = [
            'schema_version' => '3',
            'environment' => 'dev',
            'scope' => 'compiled_container_autowiring',
            'definitions' => [
                'App\\Controller\\OrderController' => [
                    'class' => 'App\\Controller\\OrderController',
                    'arguments' => [],
                    'tags' => [],
                ],
            ],
            'aliases' => [],
        ];
        $routes = [
            'order_checkout' => [
                'path' => '/checkout',
                'method' => 'GET|POST',
                'host' => 'ANY',
                'scheme' => 'ANY',
                'defaults' => ['_controller' => 'App\\Controller\\OrderController::checkout'],
            ],
        ];
        $referenceBytes = json_encode($container, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        file_put_contents($this->root.'/'.$paths['reference'], $referenceBytes);

        $graphBytes = PreparationSnapshot::json((new SymfonyGraphBuilder())->build($this->root, $container, $routes, [], [], []));
        file_put_contents($this->root.'/'.$paths['graph'], $graphBytes);

        $snapshot = (new PreparationSnapshot())->snapshot($this->root, 'vendor');
        $manifest = [
            'schema' => 1,
            'state' => 'ready',
            'enabled' => true,
            'preparation_id' => str_repeat('f', 32),
            'prepared_at' => '2026-12-19T00:00:00+00:00',
            'environment' => 'dev',
            'debug' => true,
            'vendor_directory' => 'vendor',
            'php_version' => PHP_VERSION,
            'dependencies' => SymfonyPreparation::REQUIREMENTS,
            'reference_sha256' => hash('sha256', $referenceBytes),
            'graph_sha256' => hash('sha256', $graphBytes),
            'inputs_sha256' => $snapshot['sha256'],
            'input_files' => $snapshot['files'],
        ];
        file_put_contents($this->root.'/'.$paths['manifest'], PreparationSnapshot::json($manifest));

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
