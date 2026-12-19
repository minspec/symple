<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Adapter\Observer\PlaneDriftObserver;
use Minspec\Symple\Adapter\Observer\WiringIntegrityObserver;
use Minspec\Symple\Adapter\Source\CompiledContainerFactSource;
use Minspec\Symple\Adapter\Source\PhpAstFactSource;
use Minspec\Symple\Adapter\Source\RuntimeBrowserFactSource;
use Minspec\Symple\Adapter\Source\TwigFactSource;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\SymfonyGraphBuilder;
use Minspec\Symple\SymfonyPreparation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class MultiPlaneDriftContractTest extends TestCase
{
    private string $directory;
    private string $root;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-multiplane-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testFourPlanesRemainSeparatelyQueryableAndUnsavedBufferDriftLeavesDiskUntouched(): void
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
        $bufferedController = str_replace("name: 'order_checkout'", "name: 'billing_checkout'", $diskController);
        $twigNav = "<a href=\"{{ path('order_checkout') }}\">Checkout</a>\n";

        $this->writePreparedFixture([
            'src/Controller/OrderController.php' => $diskController,
            'templates/order/nav.html.twig' => $twigNav,
            'var/symple/browser-diagnostics.json' => json_encode([
                'version' => 1,
                'responses' => [
                    [
                        'requestId' => 1,
                        'method' => 'GET',
                        'url' => 'http://localhost/checkout',
                        'turboFrame' => null,
                        'token' => 'tok200checkout',
                        'status' => 200,
                    ],
                ],
                'requestFailures' => [],
                'pageErrors' => [],
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n",
        ]);

        $diskShaBefore = hash_file('sha256', $this->root.'/src/Controller/OrderController.php');
        $twigShaBefore = hash_file('sha256', $this->root.'/templates/order/nav.html.twig');

        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 1000),
            buffers: [
                'src/Controller/OrderController.php' => $bufferedController,
            ],
        );

        self::assertTrue($context->hasBuffer('src/Controller/OrderController.php'));
        self::assertSame(Plane::Buffer, $context->planeFor('src/Controller/OrderController.php'));
        self::assertSame(Plane::Disk, $context->planeFor('templates/order/nav.html.twig'));

        $model = WorkspaceModel::compose($context, [
            new CompiledContainerFactSource(),
            new PhpAstFactSource(),
            new TwigFactSource(),
            new RuntimeBrowserFactSource(),
        ]);

        // All 4 planes remain separately queryable without collapsing into a single flat bag.
        $planes = $model->planes();
        foreach ([Plane::Buffer, Plane::Disk, Plane::Compiled, Plane::Runtime] as $expectedPlane) {
            self::assertContains($expectedPlane, $planes, 'Missing plane in WorkspaceModel: '.$expectedPlane->value);
        }

        self::assertNotNull($model->nodeOnPlane('route:order_checkout', Plane::Compiled), 'Compiled plane must retain route:order_checkout.');
        self::assertNotNull($model->nodeOnPlane('route:order_checkout', Plane::Disk), 'Disk plane must retain route:order_checkout.');
        self::assertNotNull($model->nodeOnPlane('route:order_checkout', Plane::Runtime), 'Runtime plane must retain observed route:order_checkout.');
        self::assertNotNull($model->nodeOnPlane('route:billing_checkout', Plane::Buffer), 'Buffer plane must expose renamed route:billing_checkout.');
        self::assertNull($model->nodeOnPlane('route:order_checkout', Plane::Buffer), 'Buffer plane must no longer declare route:order_checkout.');

        // PlaneDriftObserver reports buffer vs disk, buffer vs compiled, and buffer vs runtime drift.
        $driftAssessment = (new PlaneDriftObserver())->analyze($model, new Budget(maxSteps: 500));
        self::assertNotEmpty($driftAssessment->findings, 'PlaneDriftObserver must detect unsaved buffer drift.');

        $hasPairDrift = static function (array $findings, string $left, string $right): bool {
            foreach ($findings as $finding) {
                $haystack = strtolower(
                    $finding->category.' '.$finding->plane->value.' '.$finding->target.' '.$finding->message.' '.json_encode($finding->evidence, JSON_THROW_ON_ERROR),
                );
                if (str_contains($haystack, $left) && str_contains($haystack, $right)) {
                    return true;
                }
            }

            return false;
        };

        self::assertTrue(
            $hasPairDrift($driftAssessment->findings, 'buffer', 'disk'),
            'PlaneDriftObserver must report buffer vs disk drift.',
        );
        self::assertTrue(
            $hasPairDrift($driftAssessment->findings, 'buffer', 'compiled'),
            'PlaneDriftObserver must report buffer vs compiled drift.',
        );
        self::assertTrue(
            $hasPairDrift($driftAssessment->findings, 'buffer', 'runtime'),
            'PlaneDriftObserver must report buffer vs runtime drift.',
        );

        // WiringIntegrityObserver flags Twig's path('order_checkout') as broken in the effective overlay.
        $wiringAssessment = (new WiringIntegrityObserver())->analyze($model, new Budget(maxSteps: 500));
        $brokenTwig = array_values(array_filter(
            $wiringAssessment->findings,
            static function (Finding $finding): bool {
                $blob = strtolower($finding->category.' '.$finding->target.' '.$finding->message.' '.json_encode($finding->evidence, JSON_THROW_ON_ERROR));

                return str_contains($blob, 'order_checkout')
                    && (str_contains($blob, 'broken') || str_contains($blob, 'nav.html.twig'));
            },
        ));
        self::assertNotEmpty(
            $brokenTwig,
            'WiringIntegrityObserver must flag Twig path(\'order_checkout\') as broken in the effective overlay.',
        );

        // Disk remains 100% untouched byte-for-byte.
        self::assertSame($diskShaBefore, hash_file('sha256', $this->root.'/src/Controller/OrderController.php'));
        self::assertSame($diskController, file_get_contents($this->root.'/src/Controller/OrderController.php'));
        self::assertSame($twigShaBefore, hash_file('sha256', $this->root.'/templates/order/nav.html.twig'));
    }

    public function testPreparationFreshnessTracksAssetsAndTranslationsWhileExcludingSecrets(): void
    {
        $controllerJs = "import { Controller } from '@hotwired/stimulus';\nexport default class extends Controller {}\n";
        $translationsYaml = "checkout:\n  submit: Place order\n";

        $this->writePreparedFixture([
            'src/Controller/OrderController.php' => "<?php\ndeclare(strict_types=1);\nnamespace App\\Controller;\nfinal class OrderController {}\n",
            'templates/order/nav.html.twig' => "<a>Checkout</a>\n",
            'translations/messages.en.yaml' => $translationsYaml,
            'assets/controllers/checkout_controller.js' => $controllerJs,
            '.env.local' => "APP_SECRET=initial_local_secret\n",
            'config/secrets/dev/secret.txt' => "initial-dev-secret\n",
        ]);

        $snapshot = new PreparationSnapshot();

        // Baseline prepared state is fresh in BOTH PHP API and standalone provider verifier.
        $initial = $snapshot->readiness($this->root);
        self::assertTrue($initial['fresh']);
        self::assertSame('ready', $initial['state']);
        $this->assertVerifierFresh();

        // 1. Delete ONLY assets/controllers/checkout_controller.js -> BOTH report stale!
        unlink($this->root.'/assets/controllers/checkout_controller.js');
        $afterAssetDelete = $snapshot->readiness($this->root);
        self::assertFalse($afterAssetDelete['fresh'], 'Deleting assets/controllers/checkout_controller.js must invalidate PreparationSnapshot.');
        self::assertSame('stale', $afterAssetDelete['state']);
        $this->assertVerifierStale();

        // 2. Restore controller -> fresh again; modify ONLY translations/messages.en.yaml -> BOTH report stale!
        file_put_contents($this->root.'/assets/controllers/checkout_controller.js', $controllerJs);
        self::assertTrue($snapshot->readiness($this->root)['fresh']);
        $this->assertVerifierFresh();

        file_put_contents($this->root.'/translations/messages.en.yaml', "checkout:\n  submit: Complete purchase\n");
        $afterTranslationEdit = $snapshot->readiness($this->root);
        self::assertFalse($afterTranslationEdit['fresh'], 'Modifying translations/messages.en.yaml must invalidate PreparationSnapshot.');
        self::assertSame('stale', $afterTranslationEdit['state']);
        $this->assertVerifierStale();

        // 3. Re-prepare manifest with current snapshot, then edit ONLY .env.local and config/secrets/dev/secret.txt -> BOTH remain fresh!
        $this->refreshPreparationManifest();
        self::assertTrue($snapshot->readiness($this->root)['fresh']);
        $this->assertVerifierFresh();

        file_put_contents($this->root.'/'.'.env.local', "APP_SECRET=rotated_secret_value\nSTRIPE_KEY=sk_live_never_tracked\n");
        file_put_contents($this->root.'/config/secrets/dev/secret.txt', "rotated-dev-secret\n");

        $afterSecretEdit = $snapshot->readiness($this->root);
        self::assertTrue($afterSecretEdit['fresh'], 'Editing .env.local and config/secrets/dev/secret.txt must keep preparation fresh.');
        self::assertSame('ready', $afterSecretEdit['state']);
        $this->assertVerifierFresh();
    }

    /** @param array<string, string> $appFiles */
    private function writePreparedFixture(array $appFiles): void
    {
        $baseFiles = [
            'composer.json' => json_encode([
                'name' => 'acme/multiplane',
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
        ];

        foreach ($baseFiles + $appFiles as $rel => $content) {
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

        $this->refreshPreparationManifest();
    }

    private function refreshPreparationManifest(): void
    {
        $paths = PreparationSnapshot::pathsFor();
        $referenceBytes = (string) file_get_contents($this->root.'/'.$paths['reference']);
        $graphBytes = (string) file_get_contents($this->root.'/'.$paths['graph']);
        $snapshot = (new PreparationSnapshot())->snapshot($this->root, 'vendor');
        $manifest = [
            'schema' => 1,
            'state' => 'ready',
            'enabled' => true,
            'preparation_id' => str_repeat('a', 32),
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
    }

    private function assertVerifierFresh(): void
    {
        $verifier = dirname(__DIR__, 2).'/resources/mago/serena/verify-preparation.php';
        $proc = new Process([PHP_BINARY, '-n', $verifier, $this->root]);
        $proc->run();
        self::assertSame(0, $proc->getExitCode(), 'verify-preparation.php must exit 0 when fresh. stderr: '.$proc->getErrorOutput());
        $decoded = json_decode($proc->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        self::assertTrue($decoded['enabled'] ?? false);
        self::assertTrue($decoded['fresh'] ?? false);
    }

    private function assertVerifierStale(): void
    {
        $verifier = dirname(__DIR__, 2).'/resources/mago/serena/verify-preparation.php';
        $proc = new Process([PHP_BINARY, '-n', $verifier, $this->root]);
        $proc->run();
        if (0 === $proc->getExitCode()) {
            $decoded = json_decode($proc->getOutput(), true, 32, JSON_THROW_ON_ERROR);
            self::assertFalse($decoded['fresh'] ?? true, 'verify-preparation.php must report fresh === false when stale.');
        } else {
            self::assertSame(3, $proc->getExitCode(), 'verify-preparation.php must exit 3 when stale.');
            self::assertStringContainsString('stale', strtolower($proc->getErrorOutput()));
        }
    }
}
