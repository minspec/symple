<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

/**
 * Which truth plane an observation or fact came from.
 * Planes remain distinct in WorkspaceModel instead of being flattened into forced consensus.
 */
enum Plane: string
{
    case Buffer = 'buffer';
    case Disk = 'disk';
    case Compiled = 'compiled';
    case Runtime = 'runtime';
}
