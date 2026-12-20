<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support\TestKit;

use Minspec\Symple\Tests\Support\ConfigGraph;

/**
 * Independent evaluator for product observer calibration reports against
 * dev/conf/contracts/calibration.yml.
 *
 * Hard boundary: ZERO imports from Symple production observers or CalibrationHarness.
 */
final class CalibrationContractEvaluator
{
    /**
     * @param array<string, mixed>      $report
     * @param array<string, mixed>|null $spec
     */
    public function evaluateStandardReport(array $report, ?array $spec = null): ContractVerdict
    {
        $spec ??= (array) ConfigGraph::load()->ref('conf.contracts.calibration#product_calibration');
        $requiredObservers = array_map('strval', (array) ($spec['required_observers'] ?? []));
        $minBroken = (int) ($spec['min_broken_controls_per_observer'] ?? 1);
        $minValid = (int) ($spec['min_valid_controls_per_observer'] ?? 1);

        $orphans = $report['orphan_controls'] ?? [];
        if (is_array($orphans) && [] !== $orphans) {
            return ContractVerdict::fail(
                'ORPHAN_CALIBRATION_CONTROL',
                'Calibration report contains control(s) assigned to nonexistent observer(s).',
                ['orphan_controls' => $orphans],
            );
        }

        $results = $report['results'] ?? null;
        if (!is_array($results)) {
            return ContractVerdict::fail(
                'MALFORMED_CALIBRATION_REPORT',
                'Calibration report is missing per-observer results map.',
            );
        }

        foreach ($requiredObservers as $observerName) {
            if (!isset($results[$observerName]) || !is_array($results[$observerName])) {
                return ContractVerdict::fail(
                    'MISSING_REQUIRED_OBSERVER',
                    'Calibration report is missing required production observer: '.$observerName,
                    ['observer' => $observerName],
                );
            }
            $obs = $results[$observerName];
            $brokenCount = (int) ($obs['expected_controls_count'] ?? 0);
            $validCount = (int) ($obs['valid_controls_count'] ?? 0);
            if ($brokenCount < $minBroken) {
                return ContractVerdict::fail(
                    'MISSING_BROKEN_CONTROL',
                    sprintf('Observer %s received %d broken control(s), expected >= %d.', $observerName, $brokenCount, $minBroken),
                    ['observer' => $observerName, 'expected_controls_count' => $brokenCount],
                );
            }
            if ($validCount < $minValid) {
                return ContractVerdict::fail(
                    'MISSING_VALID_CONTROL',
                    sprintf('Observer %s received %d valid control(s), expected >= %d.', $observerName, $validCount, $minValid),
                    ['observer' => $observerName, 'valid_controls_count' => $validCount],
                );
            }
            if (true !== ($obs['calibrated'] ?? false) || 'calibrated' !== ($obs['status'] ?? null)) {
                return ContractVerdict::fail(
                    'OBSERVER_NOT_CALIBRATED',
                    sprintf('Observer %s failed calibration (status=%s).', $observerName, (string) ($obs['status'] ?? 'null')),
                    ['observer' => $observerName, 'result' => $obs],
                );
            }
            if ((int) ($obs['false_negatives'] ?? 0) > 0 || (int) ($obs['false_positives'] ?? 0) > 0) {
                return ContractVerdict::fail(
                    'OBSERVER_DETECTION_ERROR',
                    sprintf('Observer %s recorded false negatives or false positives.', $observerName),
                    ['observer' => $observerName, 'result' => $obs],
                );
            }
        }

        if (true !== ($report['calibrated'] ?? false) || 'calibrated' !== ($report['status'] ?? null)) {
            return ContractVerdict::fail(
                'OVERALL_NOT_CALIBRATED',
                sprintf('Overall calibration status is %s, expected calibrated.', (string) ($report['status'] ?? 'null')),
                ['status' => $report['status'] ?? null],
            );
        }

        return ContractVerdict::pass('All required production observers satisfied broken and valid calibration controls.');
    }
}
