<?php

declare(strict_types=1);

namespace Minspec\Symple\Tests\Support\TestKit;

/**
 * PHP test-kit fault-witness calibration classifier.
 *
 * Mirrors dev/testkit/calibration.py: classifies isolated planted defects into
 * `caught_fault`, `escaped_fault`, `unrelated_failure`, `invalid_control`, or `setup_error`.
 *
 * Hard boundary: ZERO imports from Symple production code.
 */
final class FaultWitnessRunner
{
    /**
     * @param callable(): ContractVerdict                $control
     * @param callable(): ContractVerdict                $faulty
     * @param array<string, callable(): ContractVerdict> $unaffected
     *
     * @return array{
     *     witness_id: string,
     *     classification: string,
     *     expected_violation: string,
     *     observed_violation: ?string,
     *     detail: string,
     *     evidence: array<string, mixed>
     * }
     */
    public function classify(
        string $witnessId,
        callable $control,
        callable $faulty,
        string $expectedViolation,
        array $unaffected = [],
    ): array {
        try {
            $controlVerdict = $control();
        } catch (\Throwable $e) {
            return [
                'witness_id' => $witnessId,
                'classification' => 'setup_error',
                'expected_violation' => $expectedViolation,
                'observed_violation' => null,
                'detail' => 'Control raised unexpected exception: '.$e->getMessage(),
                'evidence' => [],
            ];
        }

        if (!$controlVerdict->passed) {
            return [
                'witness_id' => $witnessId,
                'classification' => 'invalid_control',
                'expected_violation' => $expectedViolation,
                'observed_violation' => $controlVerdict->violationCode,
                'detail' => 'Healthy control failed: '.$controlVerdict->detail,
                'evidence' => $controlVerdict->evidence,
            ];
        }

        foreach ($unaffected as $name => $check) {
            try {
                $verdict = $check();
            } catch (\Throwable $e) {
                return [
                    'witness_id' => $witnessId,
                    'classification' => 'setup_error',
                    'expected_violation' => $expectedViolation,
                    'observed_violation' => null,
                    'detail' => sprintf('Unaffected control %s raised exception: %s', $name, $e->getMessage()),
                    'evidence' => [],
                ];
            }
            if (!$verdict->passed) {
                return [
                    'witness_id' => $witnessId,
                    'classification' => 'unrelated_failure',
                    'expected_violation' => $expectedViolation,
                    'observed_violation' => $verdict->violationCode,
                    'detail' => sprintf('Unaffected control %s failed: %s', $name, $verdict->detail),
                    'evidence' => $verdict->evidence,
                ];
            }
        }

        try {
            $faultVerdict = $faulty();
        } catch (\Throwable $e) {
            return [
                'witness_id' => $witnessId,
                'classification' => 'setup_error',
                'expected_violation' => $expectedViolation,
                'observed_violation' => null,
                'detail' => 'Fault witness raised unexpected exception: '.$e->getMessage(),
                'evidence' => [],
            ];
        }

        if ($faultVerdict->passed) {
            return [
                'witness_id' => $witnessId,
                'classification' => 'escaped_fault',
                'expected_violation' => $expectedViolation,
                'observed_violation' => null,
                'detail' => 'Planted fault escaped detection (contract unexpectedly passed).',
                'evidence' => $faultVerdict->evidence,
            ];
        }

        if ($faultVerdict->violationCode === $expectedViolation) {
            return [
                'witness_id' => $witnessId,
                'classification' => 'caught_fault',
                'expected_violation' => $expectedViolation,
                'observed_violation' => $faultVerdict->violationCode,
                'detail' => $faultVerdict->detail,
                'evidence' => $faultVerdict->evidence,
            ];
        }

        return [
            'witness_id' => $witnessId,
            'classification' => 'unrelated_failure',
            'expected_violation' => $expectedViolation,
            'observed_violation' => $faultVerdict->violationCode,
            'detail' => sprintf(
                'Planted fault failed with %s instead of expected %s: %s',
                (string) ($faultVerdict->violationCode ?? 'null'),
                $expectedViolation,
                $faultVerdict->detail,
            ),
            'evidence' => $faultVerdict->evidence,
        ];
    }
}
