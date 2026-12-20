<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

use Minspec\Symple\Engine\WorkspaceModel;

/**
 * Port 2: Inspect a multi-plane WorkspaceModel under a shared budget and emit
 * Findings tagged with certainty alongside explicit BlindSpots and Completeness.
 */
interface Observer
{
    public function name(): string;

    public function analyze(WorkspaceModel $model, Budget $budget): Assessment;
}
