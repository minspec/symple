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
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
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

        // PlaneDriftObserver reports exact structured buffer vs disk, buffer vs compiled, and buffer vs runtime drift.
        $driftAssessment = (new PlaneDriftObserver())->analyze($model, new Budget(maxSteps: 500));
        self::assertNotEmpty($driftAssessment->findings, 'PlaneDriftObserver must detect unsaved buffer drift.');

        $hasExactDrift = static function (array $findings, string $target, string $leftPlane, string $rightPlane, string $change): bool {
            foreach ($findings as $finding) {
                if ('plane_drift' !== $finding->category || $target !== $finding->target) {
                    continue;
                }
                $planes = (array) ($finding->evidence['planes'] ?? []);
                if (in_array($leftPlane, $planes, true)
                    && in_array($rightPlane, $planes, true)
                    && ($finding->evidence['change'] ?? null) === $change) {
                    return true;
                }
            }

            return false;
        };

        self::assertTrue(
            $hasExactDrift($driftAssessment->findings, 'route:order_checkout', 'buffer', 'disk', 'removed_in_buffer'),
            'PlaneDriftObserver must report route:order_checkout removed_in_buffer (buffer vs disk).',
        );
        self::assertTrue(
            $hasExactDrift($driftAssessment->findings, 'route:billing_checkout', 'buffer', 'disk', 'added_in_buffer'),
            'PlaneDriftObserver must report route:billing_checkout added_in_buffer (buffer vs disk).',
        );
        self::assertTrue(
            $hasExactDrift($driftAssessment->findings, 'route:order_checkout', 'buffer', 'compiled', 'stale_in_compiled'),
            'PlaneDriftObserver must report route:order_checkout stale_in_compiled (buffer vs compiled).',
        );
        self::assertTrue(
            $hasExactDrift($driftAssessment->findings, 'route:order_checkout', 'buffer', 'runtime', 'stale_in_runtime'),
            'PlaneDriftObserver must report route:order_checkout stale_in_runtime (buffer vs runtime).',
        );

        // WiringIntegrityObserver flags exact broken_reference on Twig template pointing to missing route:order_checkout.
        $wiringAssessment = (new WiringIntegrityObserver())->analyze($model, new Budget(maxSteps: 500));
        $brokenTwig = array_values(array_filter(
            $wiringAssessment->findings,
            static fn (Finding $finding): bool => 'broken_reference' === $finding->category
                && 'template:order/nav.html.twig' === $finding->target
                && 'route:order_checkout' === ($finding->evidence['missing_target'] ?? null),
        ));
        self::assertCount(
            1,
            $brokenTwig,
            'WiringIntegrityObserver must emit exact broken_reference for template:order/nav.html.twig -> route:order_checkout.',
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

    public function testRuntimeBrowserFactSourceRejectsMethodNotAllowedPostOnGetOnlyRoute(): void
    {
        (new PreparedWorkspaceFixture($this->root))
            ->writeBaseSkeleton('acme/runtime-method')
            ->writeFiles([
                'src/Controller/OrderController.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
final class OrderController extends AbstractController
{
    #[Route('/checkout', name: 'order_checkout', methods: ['GET'])]
    public function checkout(): Response
    {
        return new Response('ok');
    }
}
PHP,
                'var/symple/browser-diagnostics.json' => json_encode([
                    'version' => 1,
                    'responses' => [
                        [
                            'requestId' => 1,
                            'method' => 'POST',
                            'url' => 'http://localhost/checkout',
                            'turboFrame' => null,
                            'token' => 'tok405post',
                            'status' => 405,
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
                        'method' => 'GET',
                        'host' => 'ANY',
                        'scheme' => 'ANY',
                        'defaults' => ['_controller' => 'App\\Controller\\OrderController::checkout'],
                    ],
                ],
                preparationId: str_repeat('d', 32),
            );

        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 100),
        );
        $post405Obs = (new RuntimeBrowserFactSource())->observe($context);

        self::assertSame([], $post405Obs->nodes, 'A 405 POST to a GET-only route must NOT create a Runtime route node.');
        self::assertSame([], $post405Obs->facts, 'A 405 POST to a GET-only route must NOT emit a Proven observed_route fact.');

        // Contrast: a 200 GET to the same GET-only route IS attributed as observed_route.
        file_put_contents($this->root.'/var/symple/browser-diagnostics.json', json_encode([
            'version' => 1,
            'responses' => [
                [
                    'requestId' => 2,
                    'method' => 'GET',
                    'url' => 'http://localhost/checkout',
                    'turboFrame' => null,
                    'token' => 'tok200get',
                    'status' => 200,
                ],
            ],
            'requestFailures' => [],
            'pageErrors' => [],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");

        $get200Obs = (new RuntimeBrowserFactSource())->observe($context);
        self::assertArrayHasKey('route:order_checkout', $get200Obs->nodes);
        self::assertCount(1, $get200Obs->facts);
        self::assertSame('observed_route', $get200Obs->facts[0]->relation);
        self::assertSame('route:order_checkout', $get200Obs->facts[0]->object);
    }

    /** @param array<string, string> $appFiles */
    private function writePreparedFixture(array $appFiles): void
    {
        (new PreparedWorkspaceFixture($this->root))
            ->writeBaseSkeleton('acme/multiplane', [
                ['name' => 'symfony/framework-bundle', 'version' => '8.0.5'],
                ['name' => 'symfony/twig-bundle', 'version' => '8.0.5'],
            ])
            ->writeFiles($appFiles)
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
                preparationId: str_repeat('a', 32),
            );
    }

    private function refreshPreparationManifest(): void
    {
        (new PreparedWorkspaceFixture($this->root))->refreshManifest(str_repeat('a', 32));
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
