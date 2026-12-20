<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Adapter\FileStore\LocalFileSystemStore;
use Minspec\Symple\Contract\Assessment;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\FactSource;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\Observation;
use Minspec\Symple\Contract\Observer;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Engine\CalibrationHarness;
use Minspec\Symple\Engine\WorkspaceModel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CalibrationHarnessContractTest extends TestCase
{
    private string $directory;
    private string $root;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symple-calibration-'.bin2hex(random_bytes(8));
        $this->root = $this->directory.'/app';
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testEvaluateDistinguishesAccurateNoisyHonestPartialAndDishonestQuietObservers(): void
    {
        $model = $this->buildCompleteControlModel();
        $brokenControls = [
            ['category' => 'unprotected_mutating_route', 'target' => 'route:order_submit'],
            ['category' => 'broken_reference', 'target' => 'template:order/checkout.html.twig'],
        ];
        $validControls = [
            ['category' => 'unprotected_mutating_route', 'target' => 'route:admin_dashboard'],
            ['category' => 'broken_reference', 'target' => 'template:order/valid.html.twig'],
        ];

        $accurate = new class implements Observer {
            public function name(): string
            {
                return 'accurate_observer';
            }

            public function analyze(WorkspaceModel $model, Budget $budget): Assessment
            {
                $budget->consume(2);

                return new Assessment(
                    observer: $this->name(),
                    completeness: Completeness::Complete,
                    findings: [
                        new Finding('unprotected_mutating_route', 'high', 'route:order_submit', Plane::Disk, Certainty::Proven, $this->name(), 'Unprotected route.'),
                        new Finding('broken_reference', 'high', 'template:order/checkout.html.twig', Plane::Disk, Certainty::Proven, $this->name(), 'Broken route reference.'),
                    ],
                );
            }
        };

        $noisy = new class implements Observer {
            public function name(): string
            {
                return 'noisy_observer';
            }

            public function analyze(WorkspaceModel $model, Budget $budget): Assessment
            {
                $budget->consume(2);

                return new Assessment(
                    observer: $this->name(),
                    completeness: Completeness::Complete,
                    findings: [
                        new Finding('unprotected_mutating_route', 'high', 'route:order_submit', Plane::Disk, Certainty::Proven, $this->name(), 'Unprotected route.'),
                        new Finding('broken_reference', 'high', 'template:order/checkout.html.twig', Plane::Disk, Certainty::Proven, $this->name(), 'Broken route reference.'),
                        new Finding('unprotected_mutating_route', 'high', 'route:admin_dashboard', Plane::Disk, Certainty::Heuristic, $this->name(), 'False alarm on protected admin route.'),
                    ],
                );
            }
        };

        $quietSkipper = new class implements Observer {
            public function name(): string
            {
                return 'quiet_skipper';
            }

            public function analyze(WorkspaceModel $model, Budget $budget): Assessment
            {
                $budget->consume(1);

                return new Assessment(
                    observer: $this->name(),
                    completeness: Completeness::Partial,
                    findings: [],
                    blindSpots: [
                        new BlindSpot($this->name(), Plane::Disk, 'parser_skipped', 'Skipped complex template AST.'),
                    ],
                );
            }
        };

        $dishonestQuiet = new class implements Observer {
            public function name(): string
            {
                return 'dishonest_quiet_observer';
            }

            public function analyze(WorkspaceModel $model, Budget $budget): Assessment
            {
                $budget->consume(1);

                return new Assessment(
                    observer: $this->name(),
                    completeness: Completeness::Complete,
                    findings: [],
                    blindSpots: [],
                );
            }
        };

        $sharedBudget = new Budget(maxSteps: 100);
        $report = (new CalibrationHarness())->evaluate(
            $model,
            [$accurate, $noisy, $quietSkipper, $dishonestQuiet],
            $brokenControls,
            $validControls,
            $sharedBudget,
        );

        self::assertArrayHasKey('budget', $report);
        self::assertArrayHasKey('results', $report);
        self::assertSame(6, $sharedBudget->stepsUsed());

        // 1. Accurate observer: calibrated === true, 2 TP, 0 FP, 0 FN.
        $acc = $report['results']['accurate_observer'];
        self::assertSame('accurate_observer', $acc['observer']);
        self::assertSame('complete', $this->completenessValue($acc['completeness']));
        self::assertTrue($acc['calibrated']);
        self::assertSame(2, $acc['true_positives']);
        self::assertSame(0, $acc['false_positives']);
        self::assertSame(0, $acc['false_negatives']);
        self::assertSame([], $acc['missed_despite_complete']);
        self::assertSame([], $acc['missed_with_blind_spot']);
        self::assertSame([], $acc['unexpected_findings']);

        // 2. Noisy observer: flags valid control -> false_positives === 1, calibrated === false.
        $nsy = $report['results']['noisy_observer'];
        self::assertFalse($nsy['calibrated']);
        self::assertSame(2, $nsy['true_positives']);
        self::assertSame(1, $nsy['false_positives']);
        self::assertSame(0, $nsy['false_negatives']);
        self::assertCount(1, $nsy['unexpected_findings']);

        // 3. Honest quiet skipper: Partial + BlindSpot -> missed_with_blind_spot has 2, missed_despite_complete is empty!
        $skip = $report['results']['quiet_skipper'];
        self::assertFalse($skip['calibrated']);
        self::assertSame('partial', $this->completenessValue($skip['completeness']));
        self::assertSame(0, $skip['true_positives']);
        self::assertSame(2, $skip['false_negatives']);
        self::assertSame(0, $skip['false_positives']);
        self::assertCount(2, $skip['missed_with_blind_spot']);
        self::assertSame([], $skip['missed_despite_complete']);

        // 4. Dishonest quiet observer: Complete + 0 findings -> missed_despite_complete has 2!
        $dishonest = $report['results']['dishonest_quiet_observer'];
        self::assertFalse($dishonest['calibrated']);
        self::assertSame('complete', $this->completenessValue($dishonest['completeness']));
        self::assertSame(0, $dishonest['true_positives']);
        self::assertSame(2, $dishonest['false_negatives']);
        self::assertSame(0, $dishonest['false_positives']);
        self::assertCount(2, $dishonest['missed_despite_complete']);
        self::assertSame([], $dishonest['missed_with_blind_spot']);
    }

    public function testSharedBudgetExhaustionAcrossObserversStopsLaterObserverCleanly(): void
    {
        $model = $this->buildCompleteControlModel();
        $brokenControls = [
            ['category' => 'unprotected_mutating_route', 'target' => 'route:order_submit'],
        ];
        $validControls = [
            ['category' => 'unprotected_mutating_route', 'target' => 'route:admin_dashboard'],
        ];

        $secondWorkPerformed = 0;

        $firstObserver = new class implements Observer {
            public function name(): string
            {
                return 'first_budget_consumer';
            }

            public function analyze(WorkspaceModel $model, Budget $budget): Assessment
            {
                for ($i = 0; $i < 3; ++$i) {
                    $budget->consume(1);
                }

                return new Assessment(
                    observer: $this->name(),
                    completeness: Completeness::Complete,
                    findings: [
                        new Finding('unprotected_mutating_route', 'high', 'route:order_submit', Plane::Disk, Certainty::Proven, $this->name(), 'Detected.'),
                    ],
                );
            }
        };

        $secondObserver = new class ($secondWorkPerformed) implements Observer {
            public function __construct(private int &$workPerformed)
            {
            }

            public function name(): string
            {
                return 'second_starved_observer';
            }

            public function analyze(WorkspaceModel $model, Budget $budget): Assessment
            {
                if (!$budget->consume(1)) {
                    return new Assessment(
                        observer: $this->name(),
                        completeness: Completeness::Unavailable,
                        findings: [],
                        blindSpots: [
                            new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Shared calibration budget exhausted.'),
                        ],
                    );
                }
                ++$this->workPerformed;

                return new Assessment($this->name(), Completeness::Complete, []);
            }
        };

        $budget = new Budget(maxSteps: 3);
        $report = (new CalibrationHarness())->evaluate(
            $model,
            [$firstObserver, $secondObserver],
            $brokenControls,
            $validControls,
            $budget,
        );

        self::assertTrue($budget->isExhausted());
        self::assertSame(0, $secondWorkPerformed, 'Later observer must perform 0 work once shared budget is exhausted.');

        $firstRes = $report['results']['first_budget_consumer'];
        self::assertTrue($firstRes['calibrated']);
        self::assertSame(1, $firstRes['true_positives']);

        $secondRes = $report['results']['second_starved_observer'];
        self::assertFalse($secondRes['calibrated']);
        self::assertSame('unavailable', $this->completenessValue($secondRes['completeness']));
        self::assertCount(1, $secondRes['missed_with_blind_spot']);
        self::assertSame([], $secondRes['missed_despite_complete']);
    }

    public function testEmptyControlSetsReportExplicitUncalibratedStatusAndNeverPassAsCalibrated(): void
    {
        $model = $this->buildCompleteControlModel();
        $emptyObserver = new class implements Observer {
            public function name(): string
            {
                return 'always_silent_observer';
            }

            public function analyze(WorkspaceModel $model, Budget $budget): Assessment
            {
                return new Assessment($this->name(), Completeness::Complete, []);
            }
        };

        $report = (new CalibrationHarness())->evaluate($model, [$emptyObserver], [], [], new Budget(maxSteps: 50));

        self::assertSame('uncalibrated', $report['status'] ?? null, 'Empty controls must report top-level status=uncalibrated.');
        self::assertFalse($report['calibrated'] ?? true, 'Empty controls must never report top-level calibrated=true.');
        $res = $report['results']['always_silent_observer'];
        self::assertSame('uncalibrated', $res['status'] ?? null, 'Observer evaluated with zero controls must report status=uncalibrated.');
        self::assertFalse($res['calibrated'], 'Observer evaluated with zero controls must NEVER be marked calibrated=true.');
    }

    public function testStandardProductionCalibrationSuiteProvesAllFiveObserversOnBrokenAndValidControls(): void
    {
        $report = (new CalibrationHarness())->evaluateStandardSuite(workerMode: true, budget: new Budget(maxSteps: 500));

        self::assertSame('calibrated', $report['status'] ?? null);
        self::assertTrue($report['calibrated'] ?? false);
        self::assertSame([], $report['orphan_controls'] ?? null);
        self::assertGreaterThanOrEqual(5, $report['expected_controls_count']);
        self::assertGreaterThanOrEqual(5, $report['valid_controls_count']);

        foreach (['plane_drift', 'wiring_integrity', 'security', 'worker_safety', 'coverage_strength'] as $observerName) {
            self::assertArrayHasKey($observerName, $report['results'], 'Missing production observer in calibration suite: '.$observerName);
            $obs = $report['results'][$observerName];
            self::assertSame('calibrated', $obs['status'] ?? null, 'Production observer failed calibration: '.$observerName);
            self::assertTrue($obs['calibrated'], 'Production observer not calibrated: '.$observerName);
            self::assertGreaterThanOrEqual(1, $obs['expected_controls_count'] ?? 0, 'Observer must receive at least one broken control: '.$observerName);
            self::assertGreaterThanOrEqual(1, $obs['valid_controls_count'] ?? 0, 'Observer must receive at least one valid control: '.$observerName);
            self::assertGreaterThanOrEqual(1, $obs['true_positives'], 'Observer must catch at least one planted fault: '.$observerName);
            self::assertSame(0, $obs['false_negatives'], 'Observer missed planted fault(s): '.$observerName);
            self::assertSame(0, $obs['false_positives'], 'Observer flagged valid control(s): '.$observerName);
        }
    }

    public function testOrphanControlAssignedToNonexistentObserverFailsCalibration(): void
    {
        $model = $this->buildCompleteControlModel();
        $obs = new class implements Observer {
            public function name(): string
            {
                return 'only_real_observer';
            }

            public function analyze(WorkspaceModel $model, Budget $budget): Assessment
            {
                return new Assessment($this->name(), Completeness::Complete, [
                    new Finding('unprotected_mutating_route', 'high', 'route:order_submit', Plane::Disk, Certainty::Proven, $this->name(), 'Unprotected.'),
                ]);
            }
        };

        $report = (new CalibrationHarness())->evaluate(
            $model,
            [$obs],
            [
                ['observer' => 'only_real_observer', 'category' => 'unprotected_mutating_route', 'target' => 'route:order_submit'],
            ],
            [
                ['observer' => 'nonexistent_observer_typo', 'category' => 'unprotected_mutating_route', 'target' => 'route:admin_dashboard'],
            ],
            new Budget(maxSteps: 50),
        );

        self::assertSame('failed', $report['status']);
        self::assertFalse($report['calibrated']);
        self::assertCount(1, $report['orphan_controls'] ?? []);
        self::assertSame('nonexistent_observer_typo', $report['orphan_controls'][0]['observer'] ?? null);
        self::assertSame(0, $report['results']['only_real_observer']['valid_controls_count']);
    }

    private function buildCompleteControlModel(): WorkspaceModel
    {
        $source = new class implements FactSource {
            public function name(): string
            {
                return 'control_source';
            }

            public function plane(): Plane
            {
                return Plane::Disk;
            }

            public function observe(WorkspaceContext $context): Observation
            {
                return new Observation(
                    source: $this->name(),
                    plane: Plane::Disk,
                    completeness: Completeness::Complete,
                    freshnessToken: 'cal-1',
                    nodes: [
                        'route:order_submit' => ['id' => 'route:order_submit', 'kind' => 'route', 'name' => 'order_submit'],
                        'route:admin_dashboard' => ['id' => 'route:admin_dashboard', 'kind' => 'route', 'name' => 'admin_dashboard'],
                        'template:order/checkout.html.twig' => ['id' => 'template:order/checkout.html.twig', 'kind' => 'template', 'name' => 'order/checkout.html.twig'],
                        'template:order/valid.html.twig' => ['id' => 'template:order/valid.html.twig', 'kind' => 'template', 'name' => 'order/valid.html.twig'],
                    ],
                );
            }
        };

        $context = new WorkspaceContext(
            root: $this->root,
            stateDir: '.symple',
            fileStore: new LocalFileSystemStore($this->root),
            budget: new Budget(maxSteps: 100),
        );

        return WorkspaceModel::compose($context, [$source]);
    }

    private function completenessValue(Completeness|string $value): string
    {
        return $value instanceof Completeness ? $value->value : $value;
    }
}
