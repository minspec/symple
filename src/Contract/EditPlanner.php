<?php

declare(strict_types=1);

namespace Minspec\Symple\Contract;

use Minspec\Symple\Engine\WorkspaceModel;

/**
 * Port 3: Translate a semantic refactoring intent against a WorkspaceModel into
 * syntax-verified edits and explicit BlindSpots without touching disk.
 */
interface EditPlanner
{
    public function name(): string;

    /** @return non-empty-list<string> */
    public function actions(): array;

    public function plan(WorkspaceModel $model, WorkspaceContext $context, EditIntent $intent): PatchPlan;
}
