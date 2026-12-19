<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Port 1: Observe one slice of one truth plane under a shared budget and emit
 * typed Facts plus explicit BlindSpots and a freshness token.
 */
interface FactSource
{
    public function name(): string;

    public function plane(): Plane;

    public function observe(WorkspaceContext $context): Observation;
}
