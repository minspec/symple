<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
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
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\FileStore;
use Minspec\Symple\Contract\NodeId;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\WorkspaceModel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class WorkspaceModelContractTest extends TestCase
{
    private string $directory;
    private string $root;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-ws-contract-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testSharedMutableStepBudgetFlowsAcrossFactSourcesAndStopsThirdSource(): void
    {
        $nowNs = 1_000_000_000;
        $budget = new Budget(
            maxSteps: 10,
            maxMs: null,
            clockNs: static function () use (&$nowNs): int {
                return $nowNs;
            },
        );
        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: $budget,
        );

        $source2ObservedRemaining = null;
        $source3WorkPerformed = 0;

        $source1 = new class implements FactSource {
            public function name(): string
            {
                return 'source_one';
            }

            public function plane(): Plane
            {
                return Plane::Disk;
            }

            public function observe(WorkspaceContext $context): Observation
            {
                for ($i = 0; $i < 4; ++$i) {
                    if (!$context->budget->consume(1)) {
                        throw new \LogicException('Expected step budget for source_one.');
                    }
                }

                return new Observation(
                    source: $this->name(),
                    plane: $this->plane(),
                    completeness: Completeness::Complete,
                    freshnessToken: 'tok-1',
                    nodes: [
                        'route:alpha' => ['id' => 'route:alpha', 'kind' => 'route', 'name' => 'alpha'],
                    ],
                );
            }
        };

        $source2 = new class ($source2ObservedRemaining) implements FactSource {
            public function __construct(private ?int &$observedRemaining)
            {
            }

            public function name(): string
            {
                return 'source_two';
            }

            public function plane(): Plane
            {
                return Plane::Compiled;
            }

            public function observe(WorkspaceContext $context): Observation
            {
                $this->observedRemaining = $context->budget->remainingSteps();
                for ($i = 0; $i < 6; ++$i) {
                    if (!$context->budget->consume(1)) {
                        throw new \LogicException('Expected step budget for source_two.');
                    }
                }

                return new Observation(
                    source: $this->name(),
                    plane: $this->plane(),
                    completeness: Completeness::Complete,
                    freshnessToken: 'tok-2',
                    nodes: [
                        'route:beta' => ['id' => 'route:beta', 'kind' => 'route', 'name' => 'beta'],
                    ],
                );
            }
        };

        $source3 = new class ($source3WorkPerformed) implements FactSource {
            public function __construct(private int &$workPerformed)
            {
            }

            public function name(): string
            {
                return 'source_three';
            }

            public function plane(): Plane
            {
                return Plane::Runtime;
            }

            public function observe(WorkspaceContext $context): Observation
            {
                if (!$context->budget->consume(1)) {
                    return new Observation(
                        source: $this->name(),
                        plane: $this->plane(),
                        completeness: Completeness::Unavailable,
                        freshnessToken: 'tok-exhausted',
                        blindSpots: [
                            new BlindSpot(
                                source: $this->name(),
                                plane: $this->plane(),
                                kind: 'budget_exhausted',
                                reason: 'Step budget exhausted before source_three could observe.',
                            ),
                        ],
                    );
                }
                ++$this->workPerformed;

                return new Observation(
                    source: $this->name(),
                    plane: $this->plane(),
                    completeness: Completeness::Complete,
                    freshnessToken: 'tok-3',
                    nodes: [
                        'route:gamma' => ['id' => 'route:gamma', 'kind' => 'route', 'name' => 'gamma'],
                    ],
                );
            }
        };

        $model = WorkspaceModel::compose($context, [$source1, $source2, $source3]);

        // Source #2 observed exact remaining step budget after source #1 consumed 4 of 10.
        self::assertSame(6, $source2ObservedRemaining);
        self::assertSame(10, $budget->stepsUsed());
        self::assertSame(0, $budget->remainingSteps());
        self::assertTrue($budget->isExhausted());
        self::assertFalse($budget->consume(1));

        // Source #3 performed zero work and did not add nodes.
        self::assertSame(0, $source3WorkPerformed);
        self::assertNull($model->nodeOnPlane('route:gamma', Plane::Runtime));

        // Source #3 observation must be Unavailable with a budget_exhausted blind spot.
        $observationsBySource = [];
        foreach ($model->observations() as $obs) {
            $observationsBySource[$obs->source] = $obs;
        }
        self::assertArrayHasKey('source_three', $observationsBySource);
        self::assertSame(Completeness::Unavailable, $observationsBySource['source_three']->completeness);

        $exhaustedBlindSpots = array_values(array_filter(
            $model->blindSpots(),
            static fn (BlindSpot $b): bool => 'budget_exhausted' === $b->kind && 'source_three' === $b->source,
        ));
        self::assertNotEmpty($exhaustedBlindSpots);

        // WorkspaceModel MUST NEVER report Complete when any source was cut short.
        self::assertNotSame(Completeness::Complete, $model->completeness());
    }

    public function testTimeBasedBudgetUsesInjectableClockWithoutSleeping(): void
    {
        $nowNs = 5_000_000_000;
        $budget = new Budget(
            maxSteps: null,
            maxMs: 50,
            clockNs: static function () use (&$nowNs): int {
                return $nowNs;
            },
        );

        self::assertSame(0, $budget->elapsedMs());
        self::assertSame(50, $budget->remainingMs());
        self::assertNull($budget->remainingSteps());
        self::assertFalse($budget->isExhausted());
        self::assertTrue($budget->consume(1));
        self::assertSame(1, $budget->stepsUsed());

        // Advance fake clock by 30ms -> still within 50ms budget.
        $nowNs += 30_000_000;
        self::assertSame(30, $budget->elapsedMs());
        self::assertSame(20, $budget->remainingMs());
        self::assertFalse($budget->isExhausted());
        self::assertTrue($budget->consume(1));
        self::assertSame(2, $budget->stepsUsed());

        // Advance fake clock by another 25ms (total 55ms > 50ms) -> cleanly exhausted.
        $nowNs += 25_000_000;
        self::assertSame(55, $budget->elapsedMs());
        self::assertSame(0, $budget->remainingMs());
        self::assertTrue($budget->isExhausted());
        self::assertFalse($budget->consume(1));
        self::assertSame(2, $budget->stepsUsed());

        $snapshot = $budget->toArray();
        self::assertNotEmpty($snapshot);
    }

    public function testUpstreamIncompletenessPropagatesToZeroFindingObservers(): void
    {
        $budget = new Budget(maxSteps: 1);
        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: $budget,
        );

        $completeSource = new class implements FactSource {
            public function name(): string
            {
                return 'complete_disk';
            }

            public function plane(): Plane
            {
                return Plane::Disk;
            }

            public function observe(WorkspaceContext $context): Observation
            {
                $context->budget->consume(1);

                return new Observation(
                    source: $this->name(),
                    plane: $this->plane(),
                    completeness: Completeness::Complete,
                    freshnessToken: 'disk-1',
                    nodes: [
                        'route:health' => [
                            'id' => 'route:health',
                            'kind' => 'route',
                            'name' => 'health',
                            'path' => '/health',
                            'methods' => ['GET'],
                        ],
                    ],
                );
            }
        };

        $skippedSource = new class implements FactSource {
            public function name(): string
            {
                return 'starved_compiled';
            }

            public function plane(): Plane
            {
                return Plane::Compiled;
            }

            public function observe(WorkspaceContext $context): Observation
            {
                if (!$context->budget->consume(1)) {
                    return new Observation(
                        source: $this->name(),
                        plane: $this->plane(),
                        completeness: Completeness::Unavailable,
                        freshnessToken: 'starved',
                        blindSpots: [
                            new BlindSpot($this->name(), $this->plane(), 'budget_exhausted', 'Budget exhausted.'),
                        ],
                    );
                }

                return new Observation($this->name(), $this->plane(), Completeness::Complete, 'compiled-1');
            }
        };

        $model = WorkspaceModel::compose($context, [$completeSource, $skippedSource]);
        self::assertNotSame(Completeness::Complete, $model->completeness());

        // Every built-in observer finding zero issues on an incomplete model MUST report Partial (never Complete).
        foreach ([
            new PlaneDriftObserver(),
            new SecurityObserver(),
            new WorkerSafetyObserver(),
            new WiringIntegrityObserver(),
            new CoverageStrengthObserver(),
        ] as $observer) {
            $assessment = $observer->analyze($model, new Budget(maxSteps: 100));
            self::assertSame([], $assessment->findings, 'Expected 0 findings on clean health route for '.$observer->name());
            self::assertSame(
                Completeness::Partial,
                $assessment->completeness,
                sprintf('Observer %s returned %s despite incomplete upstream WorkspaceModel.', $observer->name(), $assessment->completeness->value),
            );
            self::assertNotEmpty(
                $assessment->blindSpots,
                sprintf('Observer %s must carry upstream blind spots when reporting Partial completeness.', $observer->name()),
            );
        }
    }

    public function testGenuineSubstitutabilityRunsRealObserversOnPureInMemoryFactSources(): void
    {
        // Zero files on disk: supply a pure in-memory FileStore that refuses all filesystem reads.
        $emptyStore = new class implements FileStore {
            public function root(): string
            {
                return '/virtual-memory-only';
            }

            public function exists(string $relativePath): bool
            {
                return false;
            }

            public function isFile(string $relativePath): bool
            {
                return false;
            }

            public function isLink(string $relativePath): bool
            {
                return false;
            }

            public function read(string $relativePath): string
            {
                throw new \RuntimeException('In-memory test must never read disk: '.$relativePath);
            }

            public function sha256(string $relativePath): string
            {
                throw new \RuntimeException('In-memory test must never hash disk: '.$relativePath);
            }

            public function mode(string $relativePath): ?int
            {
                return null;
            }

            public function writeAtomic(string $relativePath, string $content, ?int $mode = null): void
            {
                throw new \RuntimeException('In-memory test must never write disk.');
            }

            public function rename(string $fromRelative, string $toRelative): void
            {
                throw new \RuntimeException('In-memory test must never rename on disk.');
            }

            public function remove(string $relativePath): void
            {
                throw new \RuntimeException('In-memory test must never remove on disk.');
            }

            public function mkdir(string $relativePath): void
            {
                throw new \RuntimeException('In-memory test must never mkdir on disk.');
            }

            public function listFiles(array $directories, string $suffix): array
            {
                return [];
            }
        };

        $context = new WorkspaceContext(
            root: '/virtual-memory-only',
            stateDir: '.symple',
            fileStore: $emptyStore,
            budget: new Budget(maxSteps: 100),
        );

        $diskSource = new class implements FactSource {
            public function name(): string
            {
                return 'synthetic_disk';
            }

            public function plane(): Plane
            {
                return Plane::Disk;
            }

            public function observe(WorkspaceContext $context): Observation
            {
                $context->budget->consume(1);

                return new Observation(
                    source: $this->name(),
                    plane: Plane::Disk,
                    completeness: Completeness::Complete,
                    freshnessToken: 'mem-disk-1',
                    nodes: [
                        'firewall:main' => [
                            'id' => 'firewall:main',
                            'kind' => 'firewall',
                            'name' => 'main',
                            'pattern' => '^/',
                            'security' => true,
                        ],
                        'route:payments_charge' => [
                            'id' => 'route:payments_charge',
                            'kind' => 'route',
                            'name' => 'payments_charge',
                            'path' => '/v2/payments/charge',
                            'methods' => ['POST'],
                        ],
                        'symbol:App\\Controller\\PaymentsController::charge' => [
                            'id' => 'symbol:App\\Controller\\PaymentsController::charge',
                            'kind' => 'symbol',
                            'name' => 'App\\Controller\\PaymentsController::charge',
                            'file' => 'src/Controller/PaymentsController.php',
                            'start_line' => 14,
                        ],
                    ],
                    facts: [
                        new Fact(
                            subject: 'route:payments_charge',
                            relation: 'handled_by',
                            object: 'symbol:App\\Controller\\PaymentsController::charge',
                            plane: Plane::Disk,
                            certainty: Certainty::Proven,
                            source: $this->name(),
                        ),
                        new Fact(
                            subject: 'symbol:App\\Controller\\PaymentsController::charge',
                            relation: 'declares_route',
                            object: 'route:payments_charge',
                            plane: Plane::Disk,
                            certainty: Certainty::Proven,
                            source: $this->name(),
                        ),
                    ],
                );
            }
        };

        $compiledSource = new class implements FactSource {
            public function name(): string
            {
                return 'synthetic_compiled';
            }

            public function plane(): Plane
            {
                return Plane::Compiled;
            }

            public function observe(WorkspaceContext $context): Observation
            {
                $context->budget->consume(1);

                return new Observation(
                    source: $this->name(),
                    plane: Plane::Compiled,
                    completeness: Completeness::Complete,
                    freshnessToken: 'mem-compiled-1',
                    nodes: [
                        'route:payments_legacy' => [
                            'id' => 'route:payments_legacy',
                            'kind' => 'route',
                            'name' => 'payments_legacy',
                            'path' => '/v1/payments/charge',
                            'methods' => ['POST'],
                        ],
                    ],
                    facts: [
                        new Fact(
                            subject: 'route:payments_legacy',
                            relation: 'handled_by',
                            object: 'symbol:App\\Controller\\PaymentsController::charge',
                            plane: Plane::Compiled,
                            certainty: Certainty::Proven,
                            source: $this->name(),
                        ),
                    ],
                );
            }
        };

        $model = WorkspaceModel::compose($context, [$diskSource, $compiledSource]);
        self::assertSame(Completeness::Complete, $model->completeness());
        self::assertNotNull($model->nodeOnPlane('route:payments_charge', Plane::Disk));
        self::assertNotNull($model->nodeOnPlane('route:payments_legacy', Plane::Compiled));

        // Real PlaneDriftObserver detects disk vs compiled route drift purely from the abstract model.
        $driftAssessment = (new PlaneDriftObserver())->analyze($model, new Budget(maxSteps: 100));
        self::assertSame(Completeness::Complete, $driftAssessment->completeness);
        self::assertNotEmpty($driftAssessment->findings);
        $driftTargets = array_map(static fn ($f): string => $f->target, $driftAssessment->findings);
        self::assertTrue(
            in_array('route:payments_charge', $driftTargets, true) || in_array('route:payments_legacy', $driftTargets, true),
            'PlaneDriftObserver must report drifted route across disk and compiled planes.',
        );

        // Real SecurityObserver detects unprotected POST route purely from the abstract model.
        $securityAssessment = (new SecurityObserver())->analyze($model, new Budget(maxSteps: 100));
        self::assertSame(Completeness::Complete, $securityAssessment->completeness);
        $unprotected = array_values(array_filter(
            $securityAssessment->findings,
            static fn ($f): bool => 'unprotected_mutating_route' === $f->category && 'route:payments_charge' === $f->target,
        ));
        self::assertNotEmpty($unprotected, 'SecurityObserver must flag route:payments_charge as unprotected_mutating_route.');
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
