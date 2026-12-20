<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Epistemic strength of an observed Fact or Finding.
 * Absence of knowledge belongs in BlindSpot and Completeness, not as a Fact.
 */
enum Certainty: string
{
    case Proven = 'proven';
    case Inferred = 'inferred';
    case Heuristic = 'heuristic';
}
