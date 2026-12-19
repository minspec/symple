<?php

declare(strict_types=1);

namespace Minspec\Symple\Adapter\Observer;

use Minspec\Symple\Contract\Assessment;
use Minspec\Symple\Contract\BlindSpot;
use Minspec\Symple\Contract\Budget;
use Minspec\Symple\Contract\Certainty;
use Minspec\Symple\Contract\Completeness;
use Minspec\Symple\Contract\Finding;
use Minspec\Symple\Contract\Observer;
use Minspec\Symple\Contract\Plane;
use Minspec\Symple\Engine\WorkspaceModel;

/**
 * Observer detecting mutable state on non-readonly services outside `__construct()`.
 */
final class WorkerSafetyObserver implements Observer
{
    public function __construct(private readonly bool $workerMode = false)
    {
    }

    public function name(): string
    {
        return 'worker_safety';
    }

    public function analyze(WorkspaceModel $model, Budget $budget): Assessment
    {
        if (!$budget->consume(1)) {
            return new Assessment(
                observer: $this->name(),
                completeness: Completeness::Unavailable,
                blindSpots: [
                    new BlindSpot($this->name(), Plane::Disk, 'budget_exhausted', 'Budget exhausted before checking worker-mode safety.'),
                ],
            );
        }

        $findings = [];
        foreach ($model->effectiveNodes('symbol') as $id => $node) {
            $mutated = $node['mutated_properties'] ?? null;
            if (!is_array($mutated) || [] === $mutated) {
                continue;
            }
            $findings[] = new Finding(
                category: 'stateful_service_mutation',
                severity: $this->workerMode ? 'high' : 'medium',
                target: $id,
                plane: isset($model->nodes(Plane::Buffer, 'symbol')[$id]) ? Plane::Buffer : Plane::Disk,
                certainty: Certainty::Proven,
                source: $this->name(),
                message: sprintf('Non-readonly class %s mutates property state (%s) outside __construct().', $id, implode(', ', array_keys($mutated))),
                evidence: ['mutated_properties' => $mutated, 'file' => $node['file'] ?? null, 'worker_mode' => $this->workerMode],
                recommendedAction: 'Make the service stateless/readonly or implement ResetInterface for worker runtimes.',
            );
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
