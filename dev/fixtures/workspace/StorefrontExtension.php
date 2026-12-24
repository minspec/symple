<?php

declare(strict_types=1);

namespace App;

use Minspec\Symple\Contract\AdapterRegistry;
use Minspec\Symple\Contract\EditIntent;
use Minspec\Symple\Contract\EditPlanner;
use Minspec\Symple\Contract\PatchPlan;
use Minspec\Symple\Contract\WorkspaceContext;
use Minspec\Symple\Contract\WorkspaceExtension;
use Minspec\Symple\Engine\WorkspaceModel;

/** A consumer protects a public route while leaving all other edits to Symple. */
final class StorefrontExtension implements WorkspaceExtension
{
    public static function apiVersion(): int
    {
        return 1;
    }

    public function configure(AdapterRegistry $adapters, WorkspaceContext $context): void
    {
        $adapters->register(new StorefrontSource('shop'));
        $adapters->decorate('planner:cross_layer_ast', static fn (EditPlanner $planner) => new class($planner) implements EditPlanner {
            public function __construct(private EditPlanner $inner)
            {
            }

            public function name(): string
            {
                return $this->inner->name();
            }

            public function actions(): array
            {
                return $this->inner->actions();
            }

            public function plan(WorkspaceModel $model, WorkspaceContext $context, EditIntent $intent): PatchPlan
            {
                if ('rename-route' === $intent->action && $model->effectiveFacts(relation: 'publishes', object: 'route:'.$intent->from)) {
                    return new PatchPlan($intent, conflicts: [['reason' => 'Public storefront route.']]);
                }

                return $this->inner->plan($model, $context, $intent);
            }
        });
    }
}
