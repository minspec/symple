<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Adapter\Observer\CoverageStrengthObserver;
use Minspec\Symple\Adapter\Observer\SecurityObserver;
use Minspec\Symple\Adapter\Observer\WorkerSafetyObserver;
use Minspec\Symple\Adapter\Planner\CrossLayerEditPlanner;
use Minspec\Symple\Adapter\Source\AssetsAndTranslationsFactSource;
use Minspec\Symple\Adapter\Source\MarkdownDocsFactSource;
use Minspec\Symple\Adapter\Source\PhpAstFactSource;
use Minspec\Symple\Adapter\Source\TwigFactSource;
use Minspec\Symple\Adapter\Source\YamlConfigFactSource;
use Minspec\Symple\Contract\AdapterRegistry;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\EditIntent;
use Minspec\Symple\Contract\Fact;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\Tests\Support\FakeSources;
use Minspec\Symple\Tests\Support\SurfaceDriver;
use Minspec\Symple\Tests\Support\TempWorkspace;
use PHPUnit\Framework\TestCase;

final class AdaptersSemanticContractTest extends TestCase
{
    private TempWorkspace $workspace;

    protected function setUp(): void
    {
        $this->workspace = TempWorkspace::create('symple-adapters');
        $this->workspace->writeJson('composer.json', ['name' => 'acme/adapters']);
    }

    protected function tearDown(): void
    {
        $this->workspace->cleanup();
    }

    public function testAdapterConflictsNeverSilentlyChangeTheSelectedObserver(): void
    {
        $initial = FakeSources::observer('review');
        $selected = FakeSources::observer('review');
        $registry = new AdapterRegistry([$initial]);
        $registry->replace('observer:review', $selected);
        foreach ([
            static fn () => $registry->register($initial),
            static fn () => $registry->replace('observer:review', $initial),
            static fn () => $registry->decorate('observer:review', static fn () => new PhpAstFactSource()),
            static fn () => $registry->disable('observer:missing'),
        ] as $conflict) {
            try {
                $conflict();
                self::fail('Invalid contribution was accepted.');
            } catch (\InvalidArgumentException) {
                self::assertSame(['observer:review' => $selected], $registry->active());
            }
        }
        self::assertSame(['register', 'replace'], array_column($registry->history()['observer:review'], 'operation'));
    }

    public function testReceiverTypedPhpFactsAndCrossLayerEditPlannerNeverRewriteNonRoutersOrUntypedObjects(): void
    {
        $this->workspace->writeFiles([
            'src/Controller/OrderController.php' => <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Controller;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
final class OrderController
{
    #[Route('/checkout', name: 'order_checkout')]
    public function checkout(UrlGeneratorInterface $urlGenerator): string
    {
        return $urlGenerator->generate('order_checkout');
    }
}
PHP,
            'src/Report/ReportGenerator.php' => "<?php\nnamespace App\\Report;\nfinal class ReportGenerator { public function generate(string \$n): string { return \$n; } }\n",
            'src/Report/BillingReport.php' => "<?php\nnamespace App\\Report;\nfinal class BillingReport { public function build(ReportGenerator \$r): string { return \$r->generate('order_checkout'); } }\n",
            'src/Helper/MysteryHelper.php' => "<?php\nnamespace App\\Helper;\nfinal class MysteryHelper { public function link(object \$m): string { return \$m->generate('order_checkout'); } }\n",
        ]);

        $context = $this->context();
        $model = WorkspaceModel::compose($context, [new PhpAstFactSource()]);

        $orderRefs = array_values(array_filter(
            $model->effectiveFacts(relation: 'references_route', object: 'route:order_checkout'),
            static fn (Fact $f): bool => str_contains($f->subject, 'OrderController'),
        ));
        self::assertNotEmpty($orderRefs);
        self::assertSame(Certainty::Proven, $orderRefs[0]->certainty);

        $billingRefs = array_filter(
            $model->effectiveFacts(relation: 'references_route'),
            static fn (Fact $f): bool => str_contains($f->subject, 'BillingReport'),
        );
        self::assertSame([], array_values($billingRefs));

        $mysteryProven = array_filter(
            $model->effectiveFacts(relation: 'references_route'),
            static fn (Fact $f): bool => str_contains($f->subject, 'MysteryHelper') && Certainty::Proven === $f->certainty,
        );
        self::assertSame([], array_values($mysteryProven));
        self::assertNotEmpty(array_filter(
            $model->blindSpots(),
            static fn (BlindSpot $b): bool => 'ambiguous_receiver' === $b->kind && str_contains((string) $b->location, 'MysteryHelper.php'),
        ));

        $planner = new CrossLayerEditPlanner();
        self::assertContains('rename-route', $planner->actions());
        $plan = $planner->plan($model, $context, new EditIntent('rename-route', 'order_checkout', 'billing_checkout'));
        $writes = [];
        foreach ($plan->writes as $w) {
            $writes[$w->path] = $w->afterContent;
        }
        self::assertArrayHasKey('src/Controller/OrderController.php', $writes);
        self::assertStringContainsString("generate('billing_checkout')", $writes['src/Controller/OrderController.php']);
        self::assertArrayNotHasKey('src/Report/BillingReport.php', $writes);
        self::assertArrayNotHasKey('src/Helper/MysteryHelper.php', $writes);
        self::assertFalse($plan->isClean());
        self::assertNotEmpty(array_filter(
            $plan->blindSpots,
            static fn (BlindSpot $b): bool => 'ambiguous_receiver' === $b->kind && str_contains((string) $b->location, 'MysteryHelper.php'),
        ));
    }

    public function testTwigComponentSlotsAndAttributesFollowingTwigExpressionInSameHtmlTag(): void
    {
        $this->workspace->writeFiles([
            'templates/order/dialog.html.twig' => "<twig:Alert type=\"info\" />\n<twig:Modal title=\"Confirm\"><twig:block name=\"footer\">OK</twig:block>Body</twig:Modal>\n",
            'templates/order/delete.html.twig' => "<form method=\"post\" action=\"{{ path('order_delete', {id: order.id}) }}\" data-turbo-confirm=\"Delete?\" data-controller=\"uxor-confirm-dialog\" style=\"color:red\">\n</form>\n",
        ]);

        $model = WorkspaceModel::compose($this->context(), [new TwigFactSource()]);

        $alert = $model->effectiveFacts(subject: 'template:order/dialog.html.twig', relation: 'uses_component', object: 'component:Alert');
        self::assertCount(1, $alert);
        self::assertTrue($alert[0]->evidence['self_closing'] ?? null);

        $modal = $model->effectiveFacts(subject: 'template:order/dialog.html.twig', relation: 'uses_component', object: 'component:Modal');
        self::assertCount(1, $modal);
        self::assertFalse($modal[0]->evidence['self_closing'] ?? null);
        self::assertTrue($modal[0]->evidence['has_children'] ?? null);
        self::assertContains('footer', $modal[0]->evidence['slots'] ?? []);

        self::assertNotEmpty($model->effectiveFacts(subject: 'template:order/delete.html.twig', relation: 'uses_protocol', object: 'protocol:turbo-confirm'));
        self::assertNotEmpty($model->effectiveFacts(subject: 'template:order/delete.html.twig', relation: 'uses_stimulus', object: 'stimulus:uxor-confirm-dialog'));
        self::assertNotEmpty($model->nodeOnPlane('template:order/delete.html.twig', Plane::Disk)['csp_inline_styles'] ?? []);
    }

    public function testTestCoverageStrengthAndWorkerSafetyEndToEndFromPhpAst(): void
    {
        $this->workspace->writeFiles([
            'src/Controller/OrderController.php' => "<?php\nnamespace App\\Controller;\nfinal class OrderController { public function submit(): string { return 'ok'; } }\n",
            'src/Controller/BillingController.php' => "<?php\nnamespace App\\Controller;\nfinal class BillingController { public function charge(): string { return 'charged'; } }\n",
            'src/Service/MutableCache.php' => "<?php\nnamespace App\\Service;\nfinal class MutableCache { private array \$items = []; public function remember(string \$k): void { \$this->items[\$k] = true; } }\n",
            'tests/ShallowOrderTest.php' => "<?php\nnamespace App\\Tests;\nuse App\\Controller\\OrderController;\nuse PHPUnit\\Framework\\TestCase;\nfinal class ShallowOrderTest extends TestCase { public function testExists(): void { self::assertTrue(class_exists(OrderController::class)); } }\n",
            'tests/DeepBillingTest.php' => "<?php\nnamespace App\\Tests;\nuse App\\Controller\\BillingController;\nuse PHPUnit\\Framework\\TestCase;\nfinal class DeepBillingTest extends TestCase { public function testCharge(): void { self::assertSame('charged', (new BillingController())->charge()); } }\n",
        ]);

        $model = WorkspaceModel::compose($this->context(), [new PhpAstFactSource()]);

        $shallow = $model->effectiveFacts(subject: 'test:App\\Tests\\ShallowOrderTest', relation: 'tests_target', object: 'symbol:App\\Controller\\OrderController');
        self::assertSame('mentions_only', $shallow[0]->evidence['strength'] ?? null);
        $deep = $model->effectiveFacts(subject: 'test:App\\Tests\\DeepBillingTest', relation: 'tests_target', object: 'symbol:App\\Controller\\BillingController');
        self::assertSame('exercises', $deep[0]->evidence['strength'] ?? null);

        $weakTargets = array_map(
            static fn (Finding $f): string => $f->target,
            array_filter((new CoverageStrengthObserver())->analyze($model, new Budget(maxSteps: 500))->findings, static fn (Finding $f): bool => 'weak_test_coverage' === $f->category),
        );
        self::assertContains('symbol:App\\Controller\\OrderController', $weakTargets);
        self::assertNotContains('symbol:App\\Controller\\BillingController', $weakTargets);

        // End-to-end PhpAstFactSource -> WorkerSafetyObserver severity escalation for workerMode.
        $normalWorker = (new WorkerSafetyObserver(workerMode: false))->analyze($model, new Budget(maxSteps: 500));
        $frankenWorker = (new WorkerSafetyObserver(workerMode: true))->analyze($model, new Budget(maxSteps: 500));
        $normalFinding = array_values(array_filter($normalWorker->findings, static fn (Finding $f): bool => str_contains($f->target, 'MutableCache')));
        $highFinding = array_values(array_filter($frankenWorker->findings, static fn (Finding $f): bool => str_contains($f->target, 'MutableCache')));
        self::assertNotEmpty($normalFinding);
        self::assertSame('medium', $normalFinding[0]->severity);
        self::assertSame('high', $highFinding[0]->severity);
    }

    public function testAmbientProtocolImpactAndOwnershipConflictForTurboConfirmControllers(): void
    {
        $this->workspace->writeFiles([
            'templates/order/delete.html.twig' => "<form method=\"post\" action=\"/orders/42/delete\" data-turbo-confirm=\"Delete?\"><button>Delete</button></form>\n",
            'templates/base.html.twig' => "<!doctype html><body data-controller=\"uxor-confirm-dialog\">{% block body %}{% endblock %}</body>\n",
            'assets/controllers/uxor_confirm_dialog_controller.js' => "import { Controller } from '@hotwired/stimulus';\nimport * as Turbo from '@hotwired/turbo';\nexport default class extends Controller { connect() { Turbo.config.forms.confirm = () => Promise.resolve(true); } }\n",
        ]);

        $model = WorkspaceModel::compose($this->context(), [new AssetsAndTranslationsFactSource(), new TwigFactSource()]);
        self::assertNotEmpty($model->effectiveFacts(subject: 'stimulus:uxor-confirm-dialog', relation: 'handles_protocol', object: 'protocol:turbo-confirm'));
        self::assertNotEmpty($model->effectiveFacts(subject: 'template:order/delete.html.twig', relation: 'uses_protocol', object: 'protocol:turbo-confirm'));

        $driver = new SurfaceDriver($this->workspace->root);
        $impact = ['action' => 'impact', 'query' => 'stimulus:uxor-confirm-dialog'];
        $result = $driver->assertCliMateParity('intel', $impact, 'intel', $impact, 0)['cli']['data'];
        self::assertArrayHasKey('protocol:turbo-confirm', $result['nodes']);
        self::assertArrayHasKey('template:order/delete.html.twig', $result['nodes']);

        $buffers = json_encode(['templates/order/delete.html.twig' => '<form></form>'], JSON_THROW_ON_ERROR);
        $edited = $driver->assertCliMateParity(
            'intel', $impact + ['--buffers' => $buffers], 'intel', $impact + ['buffers' => $buffers], 0,
        )['cli']['data'];
        self::assertArrayNotHasKey('template:order/delete.html.twig', $edited['nodes']);
        self::assertArrayHasKey('protocol:turbo-confirm', $edited['nodes']);

        $singleConflicts = array_filter(
            (new SecurityObserver())->analyze($model, new Budget(maxSteps: 500))->findings,
            static fn (Finding $f): bool => 'ambient_protocol_conflict' === $f->category,
        );
        self::assertSame([], array_values($singleConflicts));

        $this->workspace->writeFiles([
            'assets/controllers/legacy_confirm_controller.js' => "import { Controller } from '@hotwired/stimulus';\nimport * as Turbo from '@hotwired/turbo';\nexport default class extends Controller { connect() { Turbo.config.forms.confirm = () => Promise.resolve(false); } }\n",
            'templates/admin/layout.html.twig' => "<div data-controller=\"legacy-confirm\"></div>\n",
        ]);
        $conflictModel = WorkspaceModel::compose($this->context(), [new AssetsAndTranslationsFactSource(), new TwigFactSource()]);
        $conflicts = array_values(array_filter(
            (new SecurityObserver())->analyze($conflictModel, new Budget(maxSteps: 500))->findings,
            static fn (Finding $f): bool => 'ambient_protocol_conflict' === $f->category,
        ));
        self::assertSame(Certainty::Heuristic, $conflicts[0]->certainty);
        $encoded = json_encode(array_map(static fn (Finding $f): array => $f->toArray(), $conflicts), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('stimulus:uxor-confirm-dialog', $encoded);
        self::assertStringContainsString('stimulus:legacy-confirm', $encoded);
    }

    public function testYamlConfigAndMarkdownDocsFactSourcesExcludeSecretsTrackBuffersAndReportParseErrors(): void
    {
        $this->workspace->writeFiles([
            'config/packages/security.yaml' => "security:\n  firewalls:\n    main:\n      pattern: ^/\n  access_control:\n    - { path: ^/admin, roles: ROLE_ADMIN }\n",
            'config/packages/broken.yaml' => "bad: [unterminated\n",
            'config/secrets/dev/dev.decrypt.private.yaml' => "secret_token: DO_NOT_EXPOSE\n",
            'docs/GUIDE.md' => "# Guide\n\nMentions `route:order_checkout` and `firewall:main`.\n",
        ]);

        $context = $this->context(buffers: [
            'config/packages/security.yaml' => "security:\n  firewalls:\n    api:\n      pattern: ^/api\n",
        ]);

        $yamlObs = (new YamlConfigFactSource())->observe($context);
        self::assertSame(Completeness::Partial, $yamlObs->completeness);
        self::assertNotEmpty($yamlObs->blindSpots, 'Broken YAML must emit an explicit parse blind spot.');
        self::assertArrayHasKey('firewall:main', $yamlObs->nodes);
        self::assertStringNotContainsString('DO_NOT_EXPOSE', json_encode($yamlObs->nodes, JSON_THROW_ON_ERROR));

        $model = WorkspaceModel::compose($context, [new YamlConfigFactSource(), new MarkdownDocsFactSource()]);
        self::assertNotNull($model->nodeOnPlane('firewall:api', Plane::Buffer));
        self::assertNotNull($model->nodeOnPlane('firewall:main', Plane::Disk));
        self::assertNotEmpty($model->effectiveFacts(relation: 'documents', object: 'route:order_checkout'));
    }

    /** @param array<string, string> $buffers */
    private function context(array $buffers = []): WorkspaceContext
    {
        return new WorkspaceContext(
            root: $this->workspace->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->workspace->root),
            budget: new Budget(maxSteps: 2000),
            buffers: $buffers,
        );
    }
}
