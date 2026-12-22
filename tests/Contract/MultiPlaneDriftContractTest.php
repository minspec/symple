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
use Minspec\Symple\Adapter\Source\YamlConfigFactSource;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\Preparation\PreparationSnapshot;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use Minspec\Symple\Tests\Support\TestKit\OverlayContractEvaluator;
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

        // Evaluate combined structured drift & wiring findings against dev/conf/contracts/multi_plane.yml.
        $driftAssessment = (new PlaneDriftObserver())->analyze($model, new Budget(maxSteps: 500));
        $wiringAssessment = (new WiringIntegrityObserver())->analyze($model, new Budget(maxSteps: 500));
        $combinedFindings = array_map(
            static fn (Finding $finding): array => $finding->toArray(),
            [...$driftAssessment->findings, ...$wiringAssessment->findings],
        );
        $verdict = (new OverlayContractEvaluator())->evaluate(['findings' => $combinedFindings]);
        self::assertTrue($verdict->passed, $verdict->detail);

        // Disk remains 100% untouched byte-for-byte.
        self::assertSame($diskShaBefore, hash_file('sha256', $this->root.'/src/Controller/OrderController.php'));
        self::assertSame($diskController, file_get_contents($this->root.'/src/Controller/OrderController.php'));
        self::assertSame($twigShaBefore, hash_file('sha256', $this->root.'/templates/order/nav.html.twig'));
    }

    public function testImportedRoutesAreBlindSpotsWithoutHidingUnrelatedDrift(): void
    {
        (new PreparedWorkspaceFixture($this->root))->writeBaseSkeleton()->writeFiles([
            'config/routes.yaml' => <<<'YAML'
controllers: { resource: '../src/Controller/', type: attribute }
live_component: { resource: '@LiveComponentBundle/config/routes.php', prefix: /_components }
customers: { path: /customers }
YAML,
            'config/routes/tools.yml' => <<<'YAML'
when@dev:
    tools:
        resource: '@ToolsBundle/routes.xml'
        prefix: { en: /tools, fr: /outils }
        name_prefix: tools_
YAML,
        ])->publishPrepared(routes: [
            'customers' => ['path' => '/customers'],
            'ux_live_component' => ['path' => '/_components/{_live_component}/{_live_action}'],
            'tools_dashboard' => ['path' => '/outils/dashboard'],
            'deleted' => ['path' => '/_components_old'],
            'legacy_dashboard' => ['path' => '/tools/dashboard'],
        ]);

        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 100),
            buffers: ['config/routes.yaml' => "customers: { path: /customers }\nall: { resource: '@Other/routes.php' }\n"],
        );
        $model = WorkspaceModel::compose($context, [new CompiledContainerFactSource(), new PhpAstFactSource(), new YamlConfigFactSource()]);
        self::assertNull($model->nodeOnPlane('route:live_component', Plane::Disk));
        self::assertNull($model->nodeOnPlane('route:ux_live_component', Plane::Disk));
        self::assertNotNull($model->nodeOnPlane('route:ux_live_component', Plane::Compiled));

        $result = (new PlaneDriftObserver())->analyze($model, $context->budget);
        self::assertSame(Completeness::Partial, $result->completeness);
        self::assertSame(['route:deleted', 'route:legacy_dashboard'], array_column($result->findings, 'target'));
        self::assertSame('compiled_only', $result->findings[0]->evidence['change']);
        self::assertSame(['route:tools_dashboard', 'route:ux_live_component'], array_column(array_column($result->blindSpots, 'meta'), 'target'));
        self::assertSame('route_import', $result->blindSpots[1]->kind);
        self::assertSame('config/routes.yaml', $result->blindSpots[1]->location);
        self::assertSame('live_component', $result->blindSpots[1]->meta['import']);
        self::assertSame('@LiveComponentBundle/config/routes.php', $result->blindSpots[1]->meta['bundle_resource']);
    }

    public function testUnscopedBundleImportDoesNotHideRemovalOfKnownLocalRoute(): void
    {
        $routes = "home: { path: / }\nexternal: { resource: '@BillingBundle/routes.php' }\n";
        $fixture = (new PreparedWorkspaceFixture($this->root))->writeBaseSkeleton();
        $compiled = $fixture->writeFiles(['config/routes.yml' => $routes."checkout: { path: /checkout }\n"])
            ->publishPrepared(routes: [
                'home' => ['path' => '/'],
                'checkout' => ['path' => '/checkout'],
                'billing_invoices' => ['path' => '/invoices'],
            ]);
        // Retain the earlier router with its local YAML declaration evidence.
        $fixture->writeFiles(['config/routes.yml' => $routes])->publishPrepared(explicitGraphData: $compiled);

        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 100),
        );
        $model = WorkspaceModel::compose($context, [new CompiledContainerFactSource(), new YamlConfigFactSource()]);
        $result = (new PlaneDriftObserver())->analyze($model, $context->budget);
        self::assertSame(['route:checkout'], array_column($result->findings, 'target'));
        self::assertSame(Certainty::Proven, $result->findings[0]->certainty);
        self::assertSame('compiled_only', $result->findings[0]->evidence['change']);
        self::assertCount(1, $result->blindSpots);
        self::assertSame('route:billing_invoices', $result->blindSpots[0]->meta['target']);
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

    public function testRuntimeBrowserSourceDistinguishesMatchedGetFromPost405AndMissingProfiler(): void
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

        // 1. 405 POST on GET-only route must NOT emit a Runtime node or Proven fact.
        $post405Obs = (new RuntimeBrowserFactSource())->observe($context);
        self::assertSame([], $post405Obs->nodes, 'A 405 POST to a GET-only route must NOT create a Runtime route node.');
        self::assertSame([], $post405Obs->facts, 'A 405 POST to a GET-only route must NOT emit a Proven observed_route fact.');

        // 2. Contrast: 200 GET on GET-only route IS attributed as Proven observed_route.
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
        self::assertSame(Certainty::Proven, $get200Obs->facts[0]->certainty);

        // 3. Missing browser/profiler artifact is an explicit observable Unavailable outcome with a blind spot.
        unlink($this->root.'/var/symple/browser-diagnostics.json');
        $missingObs = (new RuntimeBrowserFactSource())->observe($context);
        self::assertSame(Completeness::Unavailable, $missingObs->completeness);
        self::assertNotEmpty($missingObs->blindSpots, 'Missing runtime browser artifact must emit an explicit blind spot.');
        self::assertSame([], $missingObs->nodes);
        self::assertSame([], $missingObs->facts);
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
