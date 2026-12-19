<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Observer;

use Minspec\Symple\Contract\Assessment;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\NodeId;
use Minspec\Symple\Contract\Observer;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Engine\WorkspaceModel;

/**
 * Observer auditing test coverage evidence strength: flags targets covered only
 * by shallow `mentions_only` tests (e.g. `class_exists(...)`) with zero `exercises` tests.
 */
final class CoverageStrengthObserver implements Observer
{
    public function name(): string
    {
        return 'coverage_strength';
    }

    public function analyze(WorkspaceModel $model, Budget $budget): Assessment
    {
        if (!$budget->consume(1)) {
            return new Assessment(
                observer: $this->name(),
                completeness: Completeness::Unavailable,
                blindSpots: [
                    new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted before auditing test coverage strength.'),
                ],
            );
        }

        /** @var array<string, array{exercises: list<string>, mentions_only: list<string>}> $byTarget */
        $byTarget = [];
        foreach ($model->effectiveFacts(relation: 'tests_target') as $fact) {
            $targetId = NodeId::normalize($fact->object);
            $strength = (string) ($fact->evidence['strength'] ?? 'mentions_only');
            if (!isset($byTarget[$targetId])) {
                $byTarget[$targetId] = ['exercises' => [], 'mentions_only' => []];
            }
            if ('exercises' === $strength) {
                $byTarget[$targetId]['exercises'][] = $fact->subject;
            } else {
                $byTarget[$targetId]['mentions_only'][] = $fact->subject;
            }
        }

        $findings = [];
        ksort($byTarget, SORT_STRING);
        foreach ($byTarget as $targetId => $buckets) {
            if ([] === $buckets['exercises'] && [] !== $buckets['mentions_only']) {
                $tests = array_values(array_unique($buckets['mentions_only']));
                sort($tests, SORT_STRING);
                $findings[] = new Finding(
                    category: 'weak_test_coverage',
                    severity: 'medium',
                    target: $targetId,
                    plane: Plane::Disk,
                    certainty: Certainty::Proven,
                    source: $this->name(),
                    message: sprintf(
                        '%s is only mentioned statically (mentions_only) by %s with zero tests exercising its behavior.',
                        $targetId,
                        implode(', ', $tests),
                    ),
                    evidence: [
                        'strength' => 'mentions_only',
                        'tests' => $tests,
                    ],
                    recommendedAction: 'Add a behavioral test that instantiates, invokes, or dispatches a real request to '.$targetId.'.',
                );
            }
        }

        $upstreamIncomplete = Completeness::Complete !== $model->completeness();

        return new Assessment(
            observer: $this->name(),
            completeness: $upstreamIncomplete ? Completeness::Partial : Completeness::Complete,
            findings: $findings,
            blindSpots: $upstreamIncomplete ? $model->blindSpots() : [],
        );
    }
}
