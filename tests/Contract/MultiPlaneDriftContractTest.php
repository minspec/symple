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
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\Tests\Support\PreparedWorkspaceFixture;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class MultiPlaneDriftContractTest extends TestCase
{
    private TempWorkspace $workspace;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-multiplane');
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testFourPlanesRemainSeparatelyQueryableAndUnsavedBufferDriftLeavesDiskUntouched(): void
    {
        $app = (new PreparedWorkspaceFixture($this->workspace->root))->publishOrderOverlayApp();
        $before = $this->workspace->snapshot($this->workspace->root);

        $context = new WorkspaceContext(
            root: $this->workspace->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->workspace->root),
            budget: new Budget(maxSteps: 1000),
            buffers: ['src/Controller/OrderController.php' => $app['buffered_controller']],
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

        foreach ([Plane::Buffer, Plane::Disk, Plane::Compiled, Plane::Runtime] as $plane) {
            self::assertContains($plane, $model->planes(), 'Missing plane: '.$plane->value);
        }
        self::assertNotNull($model->nodeOnPlane('route:order_checkout', Plane::Compiled));
        self::assertNotNull($model->nodeOnPlane('route:order_checkout', Plane::Disk));
        self::assertNotNull($model->nodeOnPlane('route:order_checkout', Plane::Runtime));
        self::assertNotNull($model->nodeOnPlane('route:billing_checkout', Plane::Buffer));
        self::assertNull($model->nodeOnPlane('route:order_checkout', Plane::Buffer));

        $findings = array_map(
            static fn (Finding $f): array => $f->toArray(),
            [
                ...(new PlaneDriftObserver())->analyze($model, new Budget(maxSteps: 500))->findings,
                ...(new WiringIntegrityObserver())->analyze($model, new Budget(maxSteps: 500))->findings,
            ],
        );

        self::assertHasFinding($findings, 'plane_drift', 'route:order_checkout', ['buffer', 'disk'], 'removed_in_buffer');
        self::assertHasFinding($findings, 'plane_drift', 'route:billing_checkout', ['buffer', 'disk'], 'added_in_buffer');
        self::assertHasFinding($findings, 'plane_drift', 'route:order_checkout', ['buffer', 'compiled'], 'stale_in_compiled');
        self::assertHasFinding($findings, 'plane_drift', 'route:order_checkout', ['buffer', 'runtime'], 'stale_in_runtime');
        self::assertHasFinding($findings, 'broken_reference', 'template:order/nav.html.twig', missingTarget: 'route:order_checkout');

        self::assertSame($before, $this->workspace->snapshot($this->workspace->root), 'Multi-plane overlay must never touch disk.');
    }

    public function testWiringIntegrityFlagsBrokenReferenceWhenSoleDiskRouteIsRemovedInBuffer(): void
    {
        $this->workspace->writeFiles([
            'composer.json' => json_encode(['name' => 'acme/sole-route'], JSON_THROW_ON_ERROR)."\n",
            'src/Controller/OnlyController.php' => "<?php\nnamespace App\\Controller;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\nfinal class OnlyController { #[Route('/only', name: 'only_route')] public function index(): void {} }\n",
            'templates/nav.html.twig' => "<a href=\"{{ path('only_route') }}\">Only</a>\n",
        ]);

        $context = new WorkspaceContext(
            root: $this->workspace->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->workspace->root),
            budget: new Budget(maxSteps: 500),
            buffers: [
                'src/Controller/OnlyController.php' => "<?php\nnamespace App\\Controller;\nfinal class OnlyController { public function index(): void {} }\n",
            ],
        );
        $model = WorkspaceModel::compose($context, [new PhpAstFactSource(), new TwigFactSource()]);
        $assessment = (new WiringIntegrityObserver())->analyze($model, new Budget(maxSteps: 100));

        self::assertNotEmpty($assessment->findings);
        self::assertSame('broken_reference', $assessment->findings[0]->category);
    }

    public function testStaleGraphCannotSupplyCompiledOrRuntimeRouteFacts(): void
    {
        $fixture = new PreparedWorkspaceFixture($this->workspace->root);
        $fixture->publishOrderOverlayApp();
        $fixture->markStale();
        $context = new WorkspaceContext(
            root: $this->workspace->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->workspace->root),
            budget: new Budget(maxSteps: 100),
        );

        self::assertSame(Completeness::Unavailable, (new CompiledContainerFactSource())->observe($context)->completeness);
        $runtime = (new RuntimeBrowserFactSource())->observe($context);
        self::assertTrue($runtime->meta['capture_present']);
        self::assertSame([], $runtime->facts);
        self::assertSame([], $runtime->nodes);
    }

    public function testRuntimeBrowserSourceHandlesGet200Post405MissingAndCorruptArtifacts(): void
    {
        $fixture = new PreparedWorkspaceFixture($this->workspace->root);
        $fixture->publishOrderOverlayApp(name: 'acme/runtime-method', routeMethods: 'GET', preparationId: str_repeat('d', 32));
        $context = new WorkspaceContext(
            root: $this->workspace->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->workspace->root),
            budget: new Budget(maxSteps: 100),
        );

        // 1. 200 GET on GET-only route -> Proven observed_route.
        $get200 = (new RuntimeBrowserFactSource())->observe($context);
        self::assertArrayHasKey('route:order_checkout', $get200->nodes);
        self::assertCount(1, $get200->facts);
        self::assertSame('observed_route', $get200->facts[0]->relation);
        self::assertSame('route:order_checkout', $get200->facts[0]->object);
        self::assertSame(Certainty::Proven, $get200->facts[0]->certainty);

        // 2. 405 POST on GET-only route -> NO Runtime route node or Proven fact.
        $fixture->writeBrowserDiagnostics([[
            'requestId' => 2,
            'method' => 'POST',
            'url' => 'http://localhost/checkout',
            'turboFrame' => null,
            'token' => 'tok405post',
            'status' => 405,
        ]]);
        $post405 = (new RuntimeBrowserFactSource())->observe($context);
        self::assertSame([], $post405->nodes);
        self::assertSame([], $post405->facts);

        // 3. Corrupt JSON artifact -> explicit Unavailable + blind spot.
        $this->workspace->write('var/symple/browser-diagnostics.json', '{not-valid-json');
        $corrupt = (new RuntimeBrowserFactSource())->observe($context);
        self::assertSame(Completeness::Unavailable, $corrupt->completeness);
        self::assertNotEmpty($corrupt->blindSpots);

        // 4. Missing artifact -> explicit Unavailable + blind spot.
        unlink($this->workspace->path('var/symple/browser-diagnostics.json'));
        $missing = (new RuntimeBrowserFactSource())->observe($context);
        self::assertSame(Completeness::Unavailable, $missing->completeness);
        self::assertNotEmpty($missing->blindSpots);
        self::assertSame([], $missing->nodes);
    }

    /**
     * @param list<array<string, mixed>> $findings
     * @param list<string>|null          $planes
     */
    public static function assertHasFinding(
        array $findings,
        string $category,
        string $target,
        ?array $planes = null,
        ?string $change = null,
        ?string $missingTarget = null,
    ): void {
        foreach ($findings as $finding) {
            if (($finding['category'] ?? null) !== $category || ($finding['target'] ?? null) !== $target) {
                continue;
            }
            $evidence = is_array($finding['evidence'] ?? null) ? $finding['evidence'] : [];
            if (null !== $planes) {
                $actualPlanes = $evidence['planes'] ?? null;
                if (!is_array($actualPlanes) || [] !== array_diff($planes, $actualPlanes)) {
                    continue;
                }
            }
            if (null !== $change && ($evidence['change'] ?? null) !== $change) {
                continue;
            }
            if (null !== $missingTarget && ($evidence['missing_target'] ?? null) !== $missingTarget) {
                continue;
            }

            return;
        }
        self::fail(sprintf(
            'Expected finding category=%s target=%s planes=%s change=%s missing_target=%s not found in: %s',
            $category,
            $target,
            json_encode($planes),
            (string) $change,
            (string) $missingTarget,
            json_encode($findings, JSON_PRETTY_PRINT),
        ));
    }
}
