<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Adapter\Observer\CoverageStrengthObserver;
use Minspec\Symple\Adapter\Observer\PlaneDriftObserver;
use Minspec\Symple\Adapter\Observer\SecurityObserver;
use Minspec\Symple\Adapter\Observer\WiringIntegrityObserver;
use Minspec\Symple\Adapter\Observer\WorkerSafetyObserver;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Fact;
use Minspec\Symple\Contract\NodeId;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\Tests\Support\FakeSources;
use PHPUnit\Framework\TestCase;

final class WorkspaceModelContractTest extends TestCase
{
    public function testSharedMutableStepBudgetFlowsAcrossFactSourcesAndStopsThirdSource(): void
    {
        $nowNs = 1_000_000_000;
        $budget = new Budget(maxSteps: 10, maxMs: null, clockNs: static function () use (&$nowNs): int {
            return $nowNs;
        });
        $context = new WorkspaceContext(
            root: '/virtual-memory-only',
            stateDir: '.symple',
            fileStore: FakeSources::nullFileStore(),
            budget: $budget,
        );

        $source2Remaining = null;
        $source3Work = 0;

        $source1 = FakeSources::factSource('source_one', Plane::Disk, onObserve: static function (WorkspaceContext $ctx): Observation {
            self::assertTrue($ctx->budget->consume(4));

            return new Observation('source_one', Plane::Disk, Completeness::Complete, 'tok-1', nodes: [
                'route:alpha' => ['id' => 'route:alpha', 'kind' => 'route', 'name' => 'alpha'],
            ]);
        });

        $source2 = FakeSources::factSource('source_two', Plane::Compiled, onObserve: static function (WorkspaceContext $ctx) use (&$source2Remaining): Observation {
            $source2Remaining = $ctx->budget->remainingSteps();
            self::assertTrue($ctx->budget->consume(6));

            return new Observation('source_two', Plane::Compiled, Completeness::Complete, 'tok-2', nodes: [
                'route:beta' => ['id' => 'route:beta', 'kind' => 'route', 'name' => 'beta'],
            ]);
        });

        $source3 = FakeSources::factSource('source_three', Plane::Runtime, onObserve: static function (WorkspaceContext $ctx) use (&$source3Work): Observation {
            if (!$ctx->budget->consume(1)) {
                return new Observation('source_three', Plane::Runtime, Completeness::Unavailable, 'tok-exhausted', blindSpots: [
                    new BlindSpot('source_three', Plane::Runtime, 'budget_exhausted', 'Step budget exhausted.'),
                ]);
            }
            ++$source3Work;

            return new Observation('source_three', Plane::Runtime, Completeness::Complete, 'tok-3', nodes: [
                'route:gamma' => ['id' => 'route:gamma', 'kind' => 'route', 'name' => 'gamma'],
            ]);
        });

        $model = WorkspaceModel::compose($context, [$source1, $source2, $source3]);

        self::assertSame(6, $source2Remaining);
        self::assertSame(10, $budget->stepsUsed());
        self::assertSame(0, $budget->remainingSteps());
        self::assertTrue($budget->isExhausted());
        self::assertFalse($budget->consume(1));
        self::assertSame(0, $source3Work);
        self::assertNull($model->nodeOnPlane('route:gamma', Plane::Runtime));
        self::assertNotSame(Completeness::Complete, $model->completeness());

        $observationsBySource = [];
        foreach ($model->observations() as $obs) {
            $observationsBySource[$obs->source] = $obs;
        }
        self::assertSame(Completeness::Unavailable, $observationsBySource['source_three']->completeness);
        self::assertNotEmpty(array_filter(
            $model->blindSpots(),
            static fn (BlindSpot $b): bool => 'budget_exhausted' === $b->kind && 'source_three' === $b->source,
        ));
    }

    public function testTimeBasedBudgetUsesInjectableClockWithoutSleeping(): void
    {
        $nowNs = 5_000_000_000;
        $budget = new Budget(maxSteps: null, maxMs: 50, clockNs: static function () use (&$nowNs): int {
            return $nowNs;
        });

        self::assertSame(0, $budget->elapsedMs());
        self::assertSame(50, $budget->remainingMs());
        self::assertNull($budget->remainingSteps());
        self::assertTrue($budget->consume(1));

        $nowNs += 30_000_000;
        self::assertSame(30, $budget->elapsedMs());
        self::assertSame(20, $budget->remainingMs());
        self::assertTrue($budget->consume(1));

        $nowNs += 25_000_000;
        self::assertSame(55, $budget->elapsedMs());
        self::assertSame(0, $budget->remainingMs());
        self::assertTrue($budget->isExhausted());
        self::assertFalse($budget->consume(1));

        $snapshot = $budget->toArray();
        self::assertSame(2, $snapshot['steps_used'] ?? null);
        self::assertSame(55, $snapshot['elapsed_ms'] ?? null);
        self::assertTrue($snapshot['exhausted'] ?? false);
    }

    public function testUpstreamIncompletenessPropagatesToZeroFindingObservers(): void
    {
        $context = new WorkspaceContext(
            root: '/virtual-memory-only',
            stateDir: '.symple',
            fileStore: FakeSources::nullFileStore(),
            budget: new Budget(maxSteps: 1),
        );

        $completeSource = FakeSources::factSource('complete_disk', Plane::Disk, onObserve: static function (WorkspaceContext $ctx): Observation {
            $ctx->budget->consume(1);

            return new Observation('complete_disk', Plane::Disk, Completeness::Complete, 'disk-1', nodes: [
                'route:health' => ['id' => 'route:health', 'kind' => 'route', 'name' => 'health', 'path' => '/health', 'methods' => ['GET']],
            ]);
        });
        $starvedSource = FakeSources::factSource('starved_compiled', Plane::Compiled, onObserve: static function (WorkspaceContext $ctx): Observation {
            if (!$ctx->budget->consume(1)) {
                return new Observation('starved_compiled', Plane::Compiled, Completeness::Unavailable, 'starved', blindSpots: [
                    new BlindSpot('starved_compiled', Plane::Compiled, 'budget_exhausted', 'Budget exhausted.'),
                ]);
            }

            return new Observation('starved_compiled', Plane::Compiled, Completeness::Complete, 'compiled-1');
        });

        $model = WorkspaceModel::compose($context, [$completeSource, $starvedSource]);
        self::assertNotSame(Completeness::Complete, $model->completeness());

        foreach ([
            new PlaneDriftObserver(),
            new SecurityObserver(),
            new WorkerSafetyObserver(),
            new WiringIntegrityObserver(),
            new CoverageStrengthObserver(),
        ] as $observer) {
            $assessment = $observer->analyze($model, new Budget(maxSteps: 100));
            self::assertSame([], $assessment->findings, $observer->name());
            self::assertSame(Completeness::Partial, $assessment->completeness, $observer->name());
            self::assertNotEmpty($assessment->blindSpots, $observer->name());
        }
    }

    public function testGenuineSubstitutabilityRunsRealObserversOnPureInMemoryFactSources(): void
    {
        $context = new WorkspaceContext(
            root: '/virtual-memory-only',
            stateDir: '.symple',
            fileStore: FakeSources::nullFileStore(),
            budget: new Budget(maxSteps: 100),
        );

        $diskSource = FakeSources::factSource(
            'synthetic_disk',
            Plane::Disk,
            nodes: [
                'firewall:main' => ['id' => 'firewall:main', 'kind' => 'firewall', 'name' => 'main', 'pattern' => '^/', 'security' => true],
                'route:payments_charge' => ['id' => 'route:payments_charge', 'kind' => 'route', 'name' => 'payments_charge', 'path' => '/v2/payments/charge', 'methods' => ['POST']],
                'symbol:App\\Controller\\PaymentsController::charge' => ['id' => 'symbol:App\\Controller\\PaymentsController::charge', 'kind' => 'symbol', 'name' => 'App\\Controller\\PaymentsController::charge', 'file' => 'src/Controller/PaymentsController.php', 'start_line' => 14],
            ],
            facts: [
                new Fact('route:payments_charge', 'handled_by', 'symbol:App\\Controller\\PaymentsController::charge', Plane::Disk, Certainty::Proven, 'synthetic_disk'),
                new Fact('symbol:App\\Controller\\PaymentsController::charge', 'declares_route', 'route:payments_charge', Plane::Disk, Certainty::Proven, 'synthetic_disk'),
            ],
        );
        $compiledSource = FakeSources::factSource(
            'synthetic_compiled',
            Plane::Compiled,
            nodes: [
                'route:payments_legacy' => ['id' => 'route:payments_legacy', 'kind' => 'route', 'name' => 'payments_legacy', 'path' => '/v1/payments/charge', 'methods' => ['POST']],
            ],
            facts: [
                new Fact('route:payments_legacy', 'handled_by', 'symbol:App\\Controller\\PaymentsController::charge', Plane::Compiled, Certainty::Proven, 'synthetic_compiled'),
            ],
        );

        $model = WorkspaceModel::compose($context, [$diskSource, $compiledSource]);
        self::assertSame(Completeness::Complete, $model->completeness());

        $drift = (new PlaneDriftObserver())->analyze($model, new Budget(maxSteps: 100));
        self::assertSame(Completeness::Complete, $drift->completeness);
        $driftTargets = array_map(static fn ($f): string => $f->target, $drift->findings);
        self::assertTrue(in_array('route:payments_charge', $driftTargets, true) || in_array('route:payments_legacy', $driftTargets, true));

        $security = (new SecurityObserver())->analyze($model, new Budget(maxSteps: 100));
        self::assertSame(Completeness::Complete, $security->completeness);
        self::assertNotEmpty(array_filter(
            $security->findings,
            static fn ($f): bool => 'unprotected_mutating_route' === $f->category && 'route:payments_charge' === $f->target,
        ));
    }

    public function testNodeIdCanonicalizationNormalizationStimulusAndParsing(): void
    {
        self::assertSame('route:order_checkout', NodeId::canonical('route', 'order_checkout'));
        self::assertSame('symbol:App\\Controller\\OrderController', NodeId::canonical('symbol', '\\App\\Controller\\OrderController'));
        self::assertSame('symbol:App\\Controller\\OrderController', NodeId::normalize('symbol:\\App\\Controller\\OrderController'));
        self::assertSame('uxor-confirm-dialog', NodeId::stimulusName('uxor_confirm_dialog_controller.js'));
        self::assertSame('uxor-confirm-dialog', NodeId::stimulusName('uxor_confirm_dialog_controller.ts'));
        self::assertSame('uxor-confirm-dialog', NodeId::stimulusName('uxor_confirm_dialog'));
        self::assertSame(['kind' => 'route', 'name' => 'order_checkout'], NodeId::parse('route:order_checkout'));
        self::assertSame(['kind' => 'translation', 'name' => 'messages:checkout.submit'], NodeId::parse('translation:messages:checkout.submit'));
        self::assertNull(NodeId::parse('not_a_node_id'));
    }
}
