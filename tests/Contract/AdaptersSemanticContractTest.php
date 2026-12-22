<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Adapter\Observer\CoverageStrengthObserver;
use Minspec\Symple\Adapter\Observer\SecurityObserver;
use Minspec\Symple\Adapter\Planner\CrossLayerEditPlanner;
use Minspec\Symple\Adapter\Source\AssetsAndTranslationsFactSource;
use Minspec\Symple\Adapter\Source\PhpAstFactSource;
use Minspec\Symple\Adapter\Source\TwigFactSource;
use Minspec\Symple\AstQuery;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\EditIntent;
use Minspec\Symple\Contract\Fact;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\TransactionResult;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\PatchTransaction;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\SymfonyGraphBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class AdaptersSemanticContractTest extends TestCase
{
    private string $directory;
    private string $root;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-adapters-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        mkdir($this->root, 0777, true);
        file_put_contents($this->root.'/composer.json', json_encode(['name' => 'acme/adapters'], JSON_THROW_ON_ERROR)."\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testReceiverTypedPhpFactsAndCrossLayerEditPlannerNeverRewriteNonRoutersOrUntypedObjects(): void
    {
        $this->writeFiles([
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
            'src/Report/ReportGenerator.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Report;

final class ReportGenerator
{
    public function generate(string $reportName): string
    {
        return $reportName;
    }
}
PHP,
            'src/Report/BillingReport.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Report;

final class BillingReport
{
    public function build(ReportGenerator $reports): string
    {
        return $reports->generate('order_checkout');
    }
}
PHP,
            'src/Helper/MysteryHelper.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Helper;

final class MysteryHelper
{
    public function link(object $mystery): string
    {
        return $mystery->generate('order_checkout');
    }
}
PHP,
        ]);

        $fileStore = new LocalFileSystemStore($this->root);
        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: $fileStore,
            budget: new Budget(maxSteps: 2000),
        );

        $model = WorkspaceModel::compose($context, [new PhpAstFactSource()]);

        // 1. OrderController with typed UrlGeneratorInterface emits a Proven references_route fact.
        $orderRouteRefs = array_values(array_filter(
            $model->effectiveFacts(relation: 'references_route', object: 'route:order_checkout'),
            static fn (Fact $f): bool => str_contains($f->subject, 'OrderController'),
        ));
        self::assertNotEmpty($orderRouteRefs, 'Typed UrlGeneratorInterface::generate() must emit a references_route fact.');
        self::assertSame(Certainty::Proven, $orderRouteRefs[0]->certainty);

        // 2. BillingReport with ReportGenerator MUST NOT emit any route reference fact.
        $billingRouteRefs = array_values(array_filter(
            $model->effectiveFacts(relation: 'references_route'),
            static fn (Fact $f): bool => str_contains($f->subject, 'BillingReport'),
        ));
        self::assertSame([], $billingRouteRefs, 'Non-router ReportGenerator::generate() must never emit a references_route fact.');

        // 3. MysteryHelper with untyped `object $mystery` MUST emit an ambiguous_receiver BlindSpot and NOT a Proven route ref.
        $mysteryProvenRefs = array_values(array_filter(
            $model->effectiveFacts(relation: 'references_route'),
            static fn (Fact $f): bool => str_contains($f->subject, 'MysteryHelper') && Certainty::Proven === $f->certainty,
        ));
        self::assertSame([], $mysteryProvenRefs, 'Untyped object->generate() must never emit a Proven references_route fact.');

        $ambiguousBlindSpots = array_values(array_filter(
            $model->blindSpots(),
            static fn (BlindSpot $b): bool => 'ambiguous_receiver' === $b->kind
                && (str_contains((string) $b->location, 'MysteryHelper.php') || str_contains(json_encode($b->meta, JSON_THROW_ON_ERROR), 'MysteryHelper')),
        ));
        self::assertNotEmpty($ambiguousBlindSpots, 'Untyped object $mystery->generate() must emit BlindSpot(kind: ambiguous_receiver).');

        // 4. CrossLayerEditPlanner rewrites OrderController ONLY, skips BillingReport, and refuses silent rewrite of MysteryHelper!
        $planner = new CrossLayerEditPlanner();
        self::assertTrue($planner->supports('rename-route'));

        $plan = $planner->plan($model, $context, new EditIntent('rename-route', 'order_checkout', 'billing_checkout'));
        $writesByPath = [];
        foreach ($plan->writes as $write) {
            $writesByPath[$write->path] = $write;
        }

        self::assertArrayHasKey('src/Controller/OrderController.php', $writesByPath);
        self::assertStringContainsString("name: 'billing_checkout'", $writesByPath['src/Controller/OrderController.php']->afterContent);
        self::assertStringContainsString("\$urlGenerator->generate('billing_checkout')", $writesByPath['src/Controller/OrderController.php']->afterContent);

        self::assertArrayNotHasKey('src/Report/BillingReport.php', $writesByPath, 'ReportGenerator::generate() must never be rewritten.');
        self::assertArrayNotHasKey('src/Helper/MysteryHelper.php', $writesByPath, 'Untyped object $mystery->generate() must never be silently rewritten.');

        $planAmbiguous = array_values(array_filter(
            $plan->blindSpots,
            static fn (BlindSpot $b): bool => 'ambiguous_receiver' === $b->kind
                && (str_contains((string) $b->location, 'MysteryHelper.php') || str_contains(json_encode($b->meta, JSON_THROW_ON_ERROR), 'MysteryHelper')),
        ));
        self::assertNotEmpty($planAmbiguous, 'PatchPlan must surface BlindSpot(kind: ambiguous_receiver) for MysteryHelper.');
        self::assertFalse($plan->isClean(), 'PatchPlan with ambiguous_receiver blind spots must not be clean.');

        // Unacknowledged commit fails closed and modifies zero files.
        $tx = new PatchTransaction($fileStore);
        $refused = $tx->commit($plan, acknowledgeBlindSpots: false);
        self::assertSame(TransactionResult::STATUS_REFUSED, $refused->status);
        self::assertFalse($refused->applied);
        self::assertStringContainsString("name: 'order_checkout'", $fileStore->read('src/Controller/OrderController.php'));
        self::assertStringContainsString("->generate('order_checkout')", $fileStore->read('src/Helper/MysteryHelper.php'));
    }

    public function testTwigComponentSyntaxDistinguishesSelfClosingFromPairedTagsWithSlots(): void
    {
        $this->writeFiles([
            'templates/order/dialog.html.twig' => <<<'TWIG'
<twig:Alert type="info" {{ ...attrs|merge({"title": "}}", "label": {value: 1}}) }} />
<twig:Modal title="Confirm"><twig:block name="footer">OK</twig:block>Body</twig:Modal>
TWIG,
            'templates/components/Modal.html.twig' => '{% props title %}{{ title }}',
        ]);

        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 1000),
            buffers: [
                'templates/new.html.twig' => '<twig:Modal {{ ...attrs }} />',
                'templates/components/Modal.html.twig' => '{% props title, open = false %}{% if title is readable_by_user %}{{ title }}{% endif %}',
            ],
        );
        $model = WorkspaceModel::compose($context, [new TwigFactSource()]);

        self::assertSame([], $model->blindSpots());
        self::assertSame(['title'], $model->nodeOnPlane('component:Modal', Plane::Disk)['props']);
        self::assertSame(['title', 'open'], $model->nodeOnPlane('component:Modal', Plane::Buffer)['props']);
        self::assertCount(1, $model->facts(Plane::Buffer, 'template:new.html.twig', 'uses_component', 'component:Modal'));
        self::assertCount(1, $model->facts(Plane::Disk, 'component:Modal', 'renders', 'template:components/Modal.html.twig'));

        $alertFacts = $model->effectiveFacts(
            subject: 'template:order/dialog.html.twig',
            relation: 'uses_component',
            object: 'component:Alert',
        );
        self::assertCount(1, $alertFacts);
        self::assertTrue($alertFacts[0]->evidence['self_closing'] ?? null, '<twig:Alert ... /> must set self_closing: true.');

        $modalFacts = $model->effectiveFacts(
            subject: 'template:order/dialog.html.twig',
            relation: 'uses_component',
            object: 'component:Modal',
        );
        self::assertCount(1, $modalFacts);
        self::assertFalse($modalFacts[0]->evidence['self_closing'] ?? null, 'Paired <twig:Modal>...</twig:Modal> must set self_closing: false.');
        self::assertTrue($modalFacts[0]->evidence['has_children'] ?? null, 'Paired <twig:Modal> with body must set has_children: true.');
        self::assertIsArray($modalFacts[0]->evidence['slots'] ?? null);
        self::assertContains('footer', $modalFacts[0]->evidence['slots']);
    }

    public function testTwigComponentTargetsAgreeAcrossGraphAstAndFacts(): void
    {
        $this->writeFiles([
            'templates/calls.html.twig' => <<<'TWIG'
{% component Modal %}Details{% endcomponent %}
{% component (widget) %}Dynamic{% endcomponent %}
{{ component(name: compact ? 'Card' : 'Table') }}
{{ component(flag ? 'Card' : fallback) }}
TWIG,
        ]);
        $graph = (new SymfonyGraphBuilder())->build($this->root, []);
        $query = (new AstQuery())->query($this->root, 'twig', ['kind' => 'component']);
        $model = WorkspaceModel::compose(new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 100),
        ), [new TwigFactSource()]);

        $expected = ['component:Card', 'component:Card', 'component:Modal', 'component:Table'];
        $uses = array_filter($graph['edges'], static fn (array $e): bool => 'uses_component' === $e['kind']);
        self::assertSame($expected, array_column($uses, 'to'));
        self::assertSame([2, 4], array_column($graph['dynamic_edges'], 'line'));
        self::assertSame(['Modal', 'Card', 'Table', 'Card'], array_column($query['matches'], 'name'));
        $targets = array_column($model->facts(Plane::Disk, relation: 'uses_component'), 'object');
        sort($targets);
        self::assertSame($expected, $targets);
        self::assertSame(['dynamic_reference', 'dynamic_reference'], array_column($model->blindSpots(), 'kind'));
    }

    public function testTestCoverageStrengthDistinguishesMentionsOnlyFromExercises(): void
    {
        $this->writeFiles([
            'src/Controller/OrderController.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Controller;

final class OrderController
{
    public function submit(): string
    {
        return 'submitted';
    }
}
PHP,
            'src/Controller/BillingController.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Controller;

final class BillingController
{
    public function charge(): string
    {
        return 'charged';
    }
}
PHP,
            'tests/ShallowOrderTest.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\OrderController;
use PHPUnit\Framework\TestCase;

final class ShallowOrderTest extends TestCase
{
    public function testOnlyChecksClassExists(): void
    {
        self::assertTrue(class_exists(OrderController::class));
    }
}
PHP,
            'tests/DeepBillingTest.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\BillingController;
use PHPUnit\Framework\TestCase;

final class DeepBillingTest extends TestCase
{
    public function testActuallyExercisesCharge(): void
    {
        $controller = new BillingController();
        self::assertSame('charged', $controller->charge());
    }
}
PHP,
        ]);

        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 2000),
        );
        $model = WorkspaceModel::compose($context, [new PhpAstFactSource()]);

        $shallowFacts = $model->effectiveFacts(
            subject: 'test:App\\Tests\\ShallowOrderTest',
            relation: 'tests_target',
            object: 'symbol:App\\Controller\\OrderController',
        );
        self::assertNotEmpty($shallowFacts, 'ShallowOrderTest must emit a tests_target fact for OrderController.');
        self::assertSame('mentions_only', $shallowFacts[0]->evidence['strength'] ?? null);

        $deepFacts = $model->effectiveFacts(
            subject: 'test:App\\Tests\\DeepBillingTest',
            relation: 'tests_target',
            object: 'symbol:App\\Controller\\BillingController',
        );
        self::assertNotEmpty($deepFacts, 'DeepBillingTest must emit a tests_target fact for BillingController.');
        self::assertSame('exercises', $deepFacts[0]->evidence['strength'] ?? null);

        // CoverageStrengthObserver flags OrderController (mentions_only) and does NOT flag BillingController (exercises).
        $assessment = (new CoverageStrengthObserver())->analyze($model, new Budget(maxSteps: 500));
        $weakTargets = array_map(
            static fn (Finding $f): string => $f->target,
            array_filter($assessment->findings, static fn (Finding $f): bool => 'weak_test_coverage' === $f->category),
        );
        self::assertContains('symbol:App\\Controller\\OrderController', $weakTargets);
        self::assertNotContains('symbol:App\\Controller\\BillingController', $weakTargets);

        // Adding a real exercising DeepOrderTest resolves weak_test_coverage for OrderController.
        $this->writeFiles([
            'tests/DeepOrderTest.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\OrderController;
use PHPUnit\Framework\TestCase;

final class DeepOrderTest extends TestCase
{
    public function testSubmitsOrder(): void
    {
        self::assertSame('submitted', (new OrderController())->submit());
    }
}
PHP,
        ]);

        $modelAfter = WorkspaceModel::compose(
            new WorkspaceContext(
                root: $this->root,
                stateDir: '.symple',
                fileStore: new LocalFileSystemStore($this->root),
                budget: new Budget(maxSteps: 2000),
            ),
            [new PhpAstFactSource()],
        );
        $deepOrderFacts = $modelAfter->effectiveFacts(
            subject: 'test:App\\Tests\\DeepOrderTest',
            relation: 'tests_target',
            object: 'symbol:App\\Controller\\OrderController',
        );
        self::assertNotEmpty($deepOrderFacts);
        self::assertSame('exercises', $deepOrderFacts[0]->evidence['strength'] ?? null);

        $assessmentAfter = (new CoverageStrengthObserver())->analyze($modelAfter, new Budget(maxSteps: 500));
        $weakTargetsAfter = array_map(
            static fn (Finding $f): string => $f->target,
            array_filter($assessmentAfter->findings, static fn (Finding $f): bool => 'weak_test_coverage' === $f->category),
        );
        self::assertNotContains('symbol:App\\Controller\\OrderController', $weakTargetsAfter);
    }

    public function testAmbientProtocolImpactAndOwnershipConflictForTurboConfirmControllers(): void
    {
        $this->writeFiles([
            'templates/order/delete.html.twig' => <<<'TWIG'
<form method="post" action="/orders/42/delete" data-turbo-confirm="Delete order?">
    <button type="submit">Delete</button>
</form>
TWIG,
            'templates/base.html.twig' => <<<'TWIG'
<!doctype html>
<html>
<body data-controller="uxor-confirm-dialog">
    {% block body %}{% endblock %}
</body>
</html>
TWIG,
            'assets/controllers/uxor_confirm_dialog_controller.js' => <<<'JS'
import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';

export default class extends Controller {
    connect() {
        Turbo.config.forms.confirm = (message, element) => Promise.resolve(window.confirm(message));
    }
}
JS,
        ]);

        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 2000),
        );
        $model = WorkspaceModel::compose($context, [
            new AssetsAndTranslationsFactSource(),
            new TwigFactSource(),
        ]);

        // Protocol facts bridge controller and form template even though delete.html.twig never mentions Stimulus!
        self::assertNotEmpty(
            $model->effectiveFacts(
                subject: 'stimulus:uxor-confirm-dialog',
                relation: 'handles_protocol',
                object: 'protocol:turbo-confirm',
            ),
            'uxor_confirm_dialog_controller.js must emit handles_protocol -> protocol:turbo-confirm.',
        );
        self::assertNotEmpty(
            $model->effectiveFacts(
                subject: 'template:order/delete.html.twig',
                relation: 'uses_protocol',
                object: 'protocol:turbo-confirm',
            ),
            'data-turbo-confirm form must emit uses_protocol -> protocol:turbo-confirm.',
        );

        // WorkspaceModel::impact traverses protocol-mediated edge: stimulus -> protocol:turbo-confirm <- delete.html.twig!
        $impact = $model->impact('stimulus:uxor-confirm-dialog', maxDepth: 3, effective: true);
        $impactedIds = $this->extractNodeIds($impact['nodes']);
        self::assertContains('protocol:turbo-confirm', $impactedIds);
        self::assertContains(
            'template:order/delete.html.twig',
            $impactedIds,
            'Impact of stimulus:uxor-confirm-dialog must reach template:order/delete.html.twig through protocol:turbo-confirm.',
        );

        // Single handler -> NO ambient_protocol_conflict.
        $singleSecurity = (new SecurityObserver())->analyze($model, new Budget(maxSteps: 500));
        $singleConflicts = array_values(array_filter(
            $singleSecurity->findings,
            static fn (Finding $f): bool => 'ambient_protocol_conflict' === $f->category,
        ));
        self::assertSame([], $singleConflicts, 'Single Turbo confirm handler must not raise ambient_protocol_conflict.');

        // Add a SECOND mounted Stimulus controller also writing Turbo.config.forms.confirm -> conflict!
        $this->writeFiles([
            'assets/controllers/legacy_confirm_controller.js' => <<<'JS'
import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';

export default class extends Controller {
    connect() {
        Turbo.config.forms.confirm = (message) => Promise.resolve(true);
    }
}
JS,
            'templates/admin/layout.html.twig' => <<<'TWIG'
<div data-controller="legacy-confirm">{% block content %}{% endblock %}</div>
TWIG,
        ]);

        $conflictModel = WorkspaceModel::compose(
            new WorkspaceContext(
                root: $this->root,
                stateDir: '.symple',
                fileStore: new LocalFileSystemStore($this->root),
                budget: new Budget(maxSteps: 2000),
            ),
            [
                new AssetsAndTranslationsFactSource(),
                new TwigFactSource(),
            ],
        );

        $conflictSecurity = (new SecurityObserver())->analyze($conflictModel, new Budget(maxSteps: 500));
        $conflicts = array_values(array_filter(
            $conflictSecurity->findings,
            static fn (Finding $f): bool => 'ambient_protocol_conflict' === $f->category,
        ));
        self::assertNotEmpty($conflicts, 'Two controllers registering Turbo.config.forms.confirm must trigger ambient_protocol_conflict.');

        $serialized = json_encode(array_map(static fn (Finding $f): array => [
            'target' => $f->target,
            'message' => $f->message,
            'evidence' => $f->evidence,
        ], $conflicts), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('stimulus:uxor-confirm-dialog', $serialized);
        self::assertStringContainsString('stimulus:legacy-confirm', $serialized);
    }

    /** @param array<string, string> $files */
    private function writeFiles(array $files): void
    {
        foreach ($files as $rel => $content) {
            $abs = $this->root.'/'.$rel;
            if (!is_dir(dirname($abs))) {
                mkdir(dirname($abs), 0777, true);
            }
            file_put_contents($abs, $content);
        }
    }

    /**
     * @param array<mixed> $nodes
     *
     * @return list<string>
     */
    private function extractNodeIds(array $nodes): array
    {
        $ids = [];
        foreach ($nodes as $key => $node) {
            if (is_array($node) && is_string($node['id'] ?? null)) {
                $ids[] = $node['id'];
            } elseif (is_string($key)) {
                $ids[] = $key;
            } elseif (is_string($node)) {
                $ids[] = $node;
            }
        }

        return array_values(array_unique($ids));
    }
}
