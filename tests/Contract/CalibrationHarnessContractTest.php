<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Contract;

use Minspec\Symple\Contract\Assessment;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Engine\CalibrationHarness;
use Minspec\Symple\Engine\WorkspaceModel;
use Minspec\Symple\Tests\Support\FakeSources;
use Minspec\Symple\WorkspaceFactory;
use PHPUnit\Framework\TestCase;

final class CalibrationHarnessContractTest extends TestCase
{
    public function testEvaluateDistinguishesAccurateNoisyHonestPartialAndDishonestQuietObservers(): void
    {
        $model = $this->controlModel();
        $brokenControls = [
            ['category' => 'unprotected_mutating_route', 'target' => 'route:order_submit'],
            ['category' => 'broken_reference', 'target' => 'template:order/checkout.html.twig'],
        ];
        $validControls = [
            ['category' => 'unprotected_mutating_route', 'target' => 'route:admin_dashboard'],
            ['category' => 'broken_reference', 'target' => 'template:order/valid.html.twig'],
        ];

        $accurate = FakeSources::observer('accurate_observer', findings: [
            new Finding('unprotected_mutating_route', 'high', 'route:order_submit', Plane::Disk, Certainty::Proven, 'accurate_observer', 'Unprotected route.'),
            new Finding('broken_reference', 'high', 'template:order/checkout.html.twig', Plane::Disk, Certainty::Proven, 'accurate_observer', 'Broken reference.'),
        ], steps: 2);

        $noisy = FakeSources::observer('noisy_observer', findings: [
            new Finding('unprotected_mutating_route', 'high', 'route:order_submit', Plane::Disk, Certainty::Proven, 'noisy_observer', 'Unprotected route.'),
            new Finding('broken_reference', 'high', 'template:order/checkout.html.twig', Plane::Disk, Certainty::Proven, 'noisy_observer', 'Broken reference.'),
            new Finding('unprotected_mutating_route', 'high', 'route:admin_dashboard', Plane::Disk, Certainty::Heuristic, 'noisy_observer', 'False alarm.'),
        ], steps: 2);

        $quietSkipper = FakeSources::observer(
            'quiet_skipper',
            completeness: Completeness::Partial,
            blindSpots: [new BlindSpot('quiet_skipper', Plane::Disk, 'parser_skipped', 'Skipped template AST.')],
            steps: 1,
        );

        $dishonestQuiet = FakeSources::observer('dishonest_quiet_observer', steps: 1);

        $sharedBudget = new Budget(maxSteps: 100);
        $report = (new CalibrationHarness())->evaluate(
            $model,
            [$accurate, $noisy, $quietSkipper, $dishonestQuiet],
            $brokenControls,
            $validControls,
            $sharedBudget,
        );

        self::assertSame(6, $sharedBudget->stepsUsed());

        $acc = $report['results']['accurate_observer'];
        self::assertTrue($acc['calibrated']);
        self::assertSame([2, 0, 0], [$acc['true_positives'], $acc['false_positives'], $acc['false_negatives']]);
        self::assertSame([], $acc['missed_despite_complete']);
        self::assertSame([], $acc['missed_with_blind_spot']);

        $nsy = $report['results']['noisy_observer'];
        self::assertFalse($nsy['calibrated']);
        self::assertSame([2, 1, 0], [$nsy['true_positives'], $nsy['false_positives'], $nsy['false_negatives']]);
        self::assertCount(1, $nsy['unexpected_findings']);

        $skip = $report['results']['quiet_skipper'];
        self::assertFalse($skip['calibrated']);
        self::assertSame('partial', $skip['completeness']);
        self::assertCount(2, $skip['missed_with_blind_spot']);
        self::assertSame([], $skip['missed_despite_complete']);

        $dishonest = $report['results']['dishonest_quiet_observer'];
        self::assertFalse($dishonest['calibrated']);
        self::assertSame('complete', $dishonest['completeness']);
        self::assertCount(2, $dishonest['missed_despite_complete']);
        self::assertSame([], $dishonest['missed_with_blind_spot']);
    }

    public function testSharedBudgetExhaustionStopsLaterObserverCleanly(): void
    {
        $model = $this->controlModel();
        $secondWork = 0;

        $first = FakeSources::observer('first_budget_consumer', findings: [
            new Finding('unprotected_mutating_route', 'high', 'route:order_submit', Plane::Disk, Certainty::Proven, 'first_budget_consumer', 'Detected.'),
        ], steps: 3);

        $second = FakeSources::observer('second_starved_observer', onAnalyze: static function (WorkspaceModel $m, Budget $b) use (&$secondWork): Assessment {
            if (!$b->consume(1)) {
                return new Assessment('second_starved_observer', Completeness::Unavailable, [], [
                    new BlindSpot('second_starved_observer', Plane::Disk, 'budget_exhausted', 'Budget exhausted.'),
                ]);
            }
            ++$secondWork;

            return new Assessment('second_starved_observer', Completeness::Complete, []);
        });

        $budget = new Budget(maxSteps: 3);
        $report = (new CalibrationHarness())->evaluate(
            $model,
            [$first, $second],
            [['category' => 'unprotected_mutating_route', 'target' => 'route:order_submit']],
            [['category' => 'unprotected_mutating_route', 'target' => 'route:admin_dashboard']],
            $budget,
        );

        self::assertTrue($budget->isExhausted());
        self::assertSame(0, $secondWork);
        self::assertTrue($report['results']['first_budget_consumer']['calibrated']);
        self::assertFalse($report['results']['second_starved_observer']['calibrated']);
        self::assertSame('unavailable', $report['results']['second_starved_observer']['completeness']);
        self::assertCount(1, $report['results']['second_starved_observer']['missed_with_blind_spot']);
    }

    public function testEmptyControlsAndOrphanControlsFailClosed(): void
    {
        $model = $this->controlModel();
        $silent = FakeSources::observer('always_silent');

        $emptyReport = (new CalibrationHarness())->evaluate($model, [$silent], [], [], new Budget(maxSteps: 50));
        self::assertSame('uncalibrated', $emptyReport['status']);
        self::assertFalse($emptyReport['calibrated']);
        self::assertSame('uncalibrated', $emptyReport['results']['always_silent']['status']);
        self::assertFalse($emptyReport['results']['always_silent']['calibrated']);

        $real = FakeSources::observer('only_real_observer', findings: [
            new Finding('unprotected_mutating_route', 'high', 'route:order_submit', Plane::Disk, Certainty::Proven, 'only_real_observer', 'Unprotected.'),
        ]);
        $orphanReport = (new CalibrationHarness())->evaluate(
            $model,
            [$real],
            [['observer' => 'only_real_observer', 'category' => 'unprotected_mutating_route', 'target' => 'route:order_submit']],
            [['observer' => 'nonexistent_observer_typo', 'category' => 'unprotected_mutating_route', 'target' => 'route:admin_dashboard']],
            new Budget(maxSteps: 50),
        );
        self::assertSame('failed', $orphanReport['status']);
        self::assertFalse($orphanReport['calibrated']);
        self::assertCount(1, $orphanReport['orphan_controls']);
        self::assertSame('nonexistent_observer_typo', $orphanReport['orphan_controls'][0]['observer']);
        self::assertSame(0, $orphanReport['results']['only_real_observer']['valid_controls_count']);
    }

    public function testStandardProductionCalibrationSuiteProvesAllFiveObservers(): void
    {
        $report = (new CalibrationHarness())->evaluateStandardSuite(WorkspaceFactory::observers(true), new Budget(maxSteps: 500));

        self::assertSame('calibrated', $report['status']);
        self::assertTrue($report['calibrated']);
        self::assertSame([], $report['orphan_controls']);
        foreach (['plane_drift', 'wiring_integrity', 'security', 'worker_safety', 'coverage_strength'] as $observer) {
            $row = $report['results'][$observer] ?? null;
            self::assertIsArray($row, 'Missing calibration result for '.$observer);
            self::assertTrue($row['calibrated'], $observer);
            self::assertGreaterThanOrEqual(1, $row['expected_controls_count'], $observer);
            self::assertGreaterThanOrEqual(1, $row['valid_controls_count'], $observer);
            self::assertGreaterThanOrEqual(1, $row['true_positives'], $observer);
            self::assertSame(0, $row['false_positives'], $observer);
            self::assertSame(0, $row['false_negatives'], $observer);
        }
    }

    private function controlModel(): WorkspaceModel
    {
        return FakeSources::modelForNodes([
            'route:order_submit' => ['id' => 'route:order_submit', 'kind' => 'route', 'name' => 'order_submit'],
            'route:admin_dashboard' => ['id' => 'route:admin_dashboard', 'kind' => 'route', 'name' => 'admin_dashboard'],
            'template:order/checkout.html.twig' => ['id' => 'template:order/checkout.html.twig', 'kind' => 'template', 'name' => 'order/checkout.html.twig'],
            'template:order/valid.html.twig' => ['id' => 'template:order/valid.html.twig', 'kind' => 'template', 'name' => 'order/valid.html.twig'],
        ], Plane::Disk);
    }
}
