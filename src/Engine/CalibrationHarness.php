<?php

declare(strict_types=1);

namespace Minspec\Symple\Engine;

use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\Observer;

/**
 * Independent observer calibration harness that evaluates competing Observers
 * against known-broken and known-valid controls under a shared monotonic Budget,
 * catching both noisy false positives and dishonest silent skips.
 */
final class CalibrationHarness
{
    /**
     * @param list<Observer>                                 $observers
     * @param list<array{category: string, target: string}>  $expectedBrokenControls
     * @param list<array{category: string, target: string}>  $validControls
     *
     * @return array<string, mixed>
     */
    public function evaluate(
        WorkspaceModel $model,
        array $observers,
        array $expectedBrokenControls,
        array $validControls,
        Budget $budget,
    ): array {
        $expectedMap = [];
        foreach ($expectedBrokenControls as $ctrl) {
            $expectedMap[$this->key($ctrl['category'], $ctrl['target'])] = $ctrl;
        }
        $validMap = [];
        foreach ($validControls as $ctrl) {
            $validMap[$this->key($ctrl['category'], $ctrl['target'])] = $ctrl;
        }

        $results = [];
        foreach ($observers as $observer) {
            $assessment = $observer->analyze($model, $budget);
            $foundKeys = [];
            $unexpected = [];

            foreach ($assessment->findings as $finding) {
                $k = $this->key($finding->category, $finding->target);
                $foundKeys[$k] = $finding;
                if (isset($validMap[$k])) {
                    $unexpected[] = $finding->toArray();
                }
            }

            $truePositives = 0;
            $missedDespiteComplete = [];
            $missedWithBlindSpot = [];
            $hasBlindSpotOrIncomplete = Completeness::Complete !== $assessment->completeness || [] !== $assessment->blindSpots;

            foreach ($expectedMap as $k => $ctrl) {
                if (isset($foundKeys[$k])) {
                    ++$truePositives;
                } elseif ($hasBlindSpotOrIncomplete) {
                    $missedWithBlindSpot[] = $ctrl;
                } else {
                    $missedDespiteComplete[] = $ctrl;
                }
            }

            $falseNegatives = count($missedDespiteComplete) + count($missedWithBlindSpot);
            $falsePositives = count($unexpected);
            $calibrated = 0 === $falsePositives
                && 0 === $falseNegatives
                && Completeness::Complete === $assessment->completeness;

            $results[$observer->name()] = [
                'observer' => $observer->name(),
                'completeness' => $assessment->completeness->value,
                'true_positives' => $truePositives,
                'false_negatives' => $falseNegatives,
                'false_positives' => $falsePositives,
                'missed_despite_complete' => $missedDespiteComplete,
                'missed_with_blind_spot' => $missedWithBlindSpot,
                'unexpected_findings' => $unexpected,
                'blind_spots' => array_map(static fn (BlindSpot $b): array => $b->toArray(), $assessment->blindSpots),
                'calibrated' => $calibrated,
            ];
        }

        return [
            'budget' => $budget->toArray(),
            'expected_controls_count' => count($expectedMap),
            'valid_controls_count' => count($validMap),
            'results' => $results,
        ];
    }

    private function key(string $category, string $target): string
    {
        return strtolower(trim($category)).'|'.trim($target);
    }
}
